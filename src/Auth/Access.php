<?php

namespace App\Auth;

use App\Http\JsonResponse;
use App\Repositories\WorkspaceRepository;
use PDO;

/**
 * Access — quem pode ver o quê no upScale 2.0 (hub/v2). Use em TODO endpoint novo de api/admin/v2/.
 *
 * Papéis
 *   super_admin      agência (dono): vê tudo, pode tudo.
 *   account_manager  Gestor de contas: só os clientes atribuídos (tabela team_assignments); monta páginas,
 *                    mexe em gateway/domínio dos seus clientes, financeiro só leitura, trata alertas.
 *   operator         Operador: só os clientes atribuídos; monta páginas. Sem gateway e sem financeiro.
 *   partner_admin    parceiro white-label: o próprio workspace e as subcontas dele.
 *   merchant_admin   cliente: só o próprio workspace.
 *
 * Autenticação (aceita os papéis de equipe; o AdminAuth puro, sem $allowTeam, recusa esses papéis
 * de propósito para os endpoints antigos não abrirem dados por engano):
 *   $auth = Access::auth($wsRepo, $config);          // array|null
 *   $auth = Access::requireAuth($wsRepo, $config);   // array, ou responde 401 em JSON e encerra
 *
 * Escopo de clientes:
 *   Access::visibleWorkspaceIds(PDO $pdo, array $auth): ?array   null = todos (super_admin); senão lista de ids (pode ser [])
 *   Access::canSeeWorkspace(PDO $pdo, array $auth, int $wsId): bool
 *   Access::workspaceIds(array $auth, ?PDO $pdo = null): ?array      atalho de visibleWorkspaceIds (usa a conexão padrão)
 *   Access::requireWorkspace(PDO $pdo, array $auth, int $wsId): void   responde 403 em JSON se não puder
 *   [$sql, $params] = Access::scopeSql(PDO $pdo, array $auth, 'o.workspace_id');
 *        devolve um trecho pronto para o WHERE: '1=1' (todos), '1=0' (nenhum) ou 'o.workspace_id IN (?,?)'.
 *
 * Permissões nomeadas:
 *   'finance.read' 'finance.write' 'partners.manage' 'team.manage' 'pages.edit' 'gateway.edit' 'alerts.manage'
 *   Access::can(array $auth, string $perm, ?int $workspaceId = null): bool   com $workspaceId, também confere o escopo
 *   Access::require(array $auth, string $perm): void   responde 403 em JSON se não puder
 *   Access::permissions(array $auth): array           lista das permissões do papel (o auth-status devolve em "perms")
 *
 * Exemplo (endpoint de uma frente):
 *   require_once __DIR__ . '/../../bootstrap.php';
 *   use App\Auth\Access;
 *   $auth = Access::requireAuth($wsRepo, $config);
 *   Access::require($auth, 'finance.read');
 *   [$where, $params] = Access::scopeSql($pdo, $auth, 'i.workspace_id');
 *   $st = $pdo->prepare("SELECT ... FROM billing_invoices i WHERE $where"); $st->execute($params);
 *
 * Regra: permissão diz O QUE o papel faz; o escopo de clientes diz ONDE. Confira os dois.
 */
final class Access
{
    public const TEAM_ROLES = ['account_manager', 'operator'];

    public const PERMS = ['finance.read', 'finance.write', 'partners.manage', 'team.manage', 'pages.edit', 'gateway.edit', 'alerts.manage'];

    private const MATRIX = [
        'super_admin'     => self::PERMS,
        'account_manager' => ['finance.read', 'pages.edit', 'gateway.edit', 'alerts.manage'],
        'operator'        => ['pages.edit'],
        'partner_admin'   => ['finance.read', 'pages.edit', 'gateway.edit', 'alerts.manage'],
        'merchant_admin'  => ['finance.read', 'pages.edit', 'gateway.edit'],
    ];

    public const ROLE_LABELS = [
        'super_admin'     => 'Super admin',
        'account_manager' => 'Gestor de contas',
        'operator'        => 'Operador',
        'partner_admin'   => 'Parceiro',
        'merchant_admin'  => 'Cliente',
    ];

    /** @var array<int, int[]> cache por usuário durante a requisição */
    private static array $assignedCache = [];

    public static function isTeamRole(?string $role): bool
    {
        return in_array((string) $role, self::TEAM_ROLES, true);
    }

    /** Autentica o token da requisição aceitando também Gestor de contas e Operador. */
    public static function auth(WorkspaceRepository $wsRepo, array $config): ?array
    {
        $adminAuth = new AdminAuth($wsRepo, (string) ($config['super_admin_token'] ?? ''));
        return $adminAuth->authenticate(AdminAuth::extractBearerToken(), true);
    }

    public static function requireAuth(WorkspaceRepository $wsRepo, array $config): array
    {
        $auth = self::auth($wsRepo, $config);
        if (!$auth) {
            JsonResponse::error('Não autenticado. Entre novamente.', 401);
        }
        return $auth;
    }

    public static function can(array $auth, string $perm, ?int $workspaceId = null): bool
    {
        if (!in_array($perm, self::MATRIX[(string) ($auth['role'] ?? '')] ?? [], true)) {
            return false;
        }
        return $workspaceId === null || self::canSeeWorkspace(\App\Database\Connection::make(), $auth, $workspaceId);
    }

    /** Atalho de visibleWorkspaceIds com a conexão padrão. */
    public static function workspaceIds(array $auth, ?PDO $pdo = null): ?array
    {
        return self::visibleWorkspaceIds($pdo ?? \App\Database\Connection::make(), $auth);
    }

    public static function permissions(array $auth): array
    {
        return array_values(self::MATRIX[(string) ($auth['role'] ?? '')] ?? []);
    }

    public static function require(array $auth, string $perm): void
    {
        if (!self::can($auth, $perm)) {
            JsonResponse::error('Seu acesso não permite esta ação.', 403, ['code' => 'forbidden', 'perm' => $perm]);
        }
    }

    /** null = todos os workspaces; array = só estes ids (pode ser vazio). */
    public static function visibleWorkspaceIds(PDO $pdo, array $auth): ?array
    {
        $role = (string) ($auth['role'] ?? '');
        if ($role === 'super_admin') {
            return null;
        }
        if (self::isTeamRole($role)) {
            return self::assignedWorkspaceIds($pdo, (int) ($auth['user_id'] ?? 0));
        }
        $ws = $auth['workspace'] ?? null;
        $wsId = is_object($ws) ? (int) $ws->id : (is_array($ws) ? (int) ($ws['id'] ?? 0) : 0);
        if ($wsId <= 0) {
            return [];
        }
        // Cliente: o próprio workspace e as subcontas, se houver (igual às rotas antigas, que sempre
        // aceitaram próprio + descendentes para quem não é master; ver Guard).
        if ($role === 'partner_admin' || $role === 'merchant_admin') {
            $ids = [$wsId];
            foreach ((new WorkspaceRepository($pdo))->findDescendants($wsId) as $d) {
                $ids[] = (int) $d->id;
            }
            return array_values(array_unique($ids));
        }
        return [];
    }

    public static function canSeeWorkspace(PDO $pdo, array $auth, int $workspaceId): bool
    {
        if ($workspaceId <= 0) {
            return false;
        }
        $ids = self::visibleWorkspaceIds($pdo, $auth);
        return $ids === null || in_array($workspaceId, $ids, true);
    }

    public static function requireWorkspace(PDO $pdo, array $auth, int $workspaceId): void
    {
        if (!self::canSeeWorkspace($pdo, $auth, $workspaceId)) {
            JsonResponse::error('Você não tem acesso a este cliente.', 403, ['code' => 'forbidden_workspace']);
        }
    }

    /** @return array{0:string,1:array} trecho de WHERE e parâmetros (só inteiros). */
    public static function scopeSql(PDO $pdo, array $auth, string $column): array
    {
        if (!preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*(\.[a-zA-Z_][a-zA-Z0-9_]*)?\z/', $column)) {
            throw new \InvalidArgumentException('Coluna inválida.');
        }
        $ids = self::visibleWorkspaceIds($pdo, $auth);
        if ($ids === null) {
            return ['1=1', []];
        }
        if (!$ids) {
            return ['1=0', []];
        }
        return [$column . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', array_map('intval', $ids)];
    }

    /** Clientes atribuídos a um membro da equipe (Gestor de contas / Operador). */
    public static function assignedWorkspaceIds(PDO $pdo, int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        if (!isset(self::$assignedCache[$userId])) {
            try {
                $st = $pdo->prepare('SELECT workspace_id FROM team_assignments WHERE user_id = ? ORDER BY workspace_id');
                $st->execute([$userId]);
                self::$assignedCache[$userId] = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            } catch (\Throwable $e) {
                self::$assignedCache[$userId] = []; // tabela ainda não migrada: ninguém vê nada
            }
        }
        return self::$assignedCache[$userId];
    }

    /** Papel de equipe gravado para o usuário (account_manager/operator) ou null. */
    public static function teamRole(PDO $pdo, int $userId): ?string
    {
        if ($userId <= 0) {
            return null;
        }
        try {
            $st = $pdo->prepare('SELECT role FROM team_members WHERE user_id = ?');
            $st->execute([$userId]);
            $role = $st->fetchColumn();
        } catch (\Throwable $e) {
            return null;
        }
        return self::isTeamRole(is_string($role) ? $role : null) ? $role : null;
    }

    /** Limpa o cache (testes e depois de mudar atribuições na mesma requisição). */
    public static function flush(): void
    {
        self::$assignedCache = [];
    }
}
