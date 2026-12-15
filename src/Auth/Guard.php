<?php
declare(strict_types=1);

namespace App\Auth;

use App\Http\JsonResponse;
use App\Repositories\WorkspaceRepository;
use PDO;

/**
 * Guard único das rotas do painel (plano 2.2): autenticação + escopo de clientes + permissão nomeada,
 * sempre pela matriz do Access. Substitui o bloco que cada rota antiga repetia à mão
 * ("se não é super_admin e o workspace não é o seu nem um descendente, 403").
 *
 *   $auth = Guard::admin($wsRepo, $config);                       // 401 sem login (exceto APP_ENV=local, como antes)
 *   Guard::workspace($pdo, $auth, $targetWsId, 'pages.edit');      // 403 fora do escopo ou sem a permissão
 *
 * As rotas antigas continuam sem aceitar os papéis de equipe (Gestor de contas, Operador): isso só muda
 * quando cada tela antiga for revista para eles (padrão $allowTeam = false, igual ao AdminAuth).
 */
final class Guard
{
    public static function admin(WorkspaceRepository $wsRepo, array $config, bool $allowTeam = false): ?array
    {
        $auth = (new AdminAuth($wsRepo, (string)($config['super_admin_token'] ?? '')))->authenticate(AdminAuth::extractBearerToken(), $allowTeam);
        if (!$auth && ($config['app_env'] ?? 'production') !== 'local') {
            JsonResponse::error('Unauthorized. Admin token required.', 401);
        }
        return $auth;
    }

    /** Escopo do cliente e permissão. Sem $auth (só em APP_ENV=local) não confere, como antes. */
    public static function workspace(PDO $pdo, ?array $auth, int $workspaceId, ?string $perm = null): void
    {
        if (!$auth) return;
        if (!Access::canSeeWorkspace($pdo, $auth, $workspaceId)) {
            JsonResponse::error('Acesso negado para este workspace.', 403, ['code' => 'forbidden_workspace']);
        }
        if ($perm !== null && !Access::can($auth, $perm)) {
            JsonResponse::error('Seu acesso não permite esta ação.', 403, ['code' => 'forbidden', 'perm' => $perm]);
        }
    }

    /** Só o master (super_admin). */
    public static function master(?array $auth, string $message = 'Só o master acessa esta área.'): void
    {
        if ($auth && ($auth['role'] ?? '') !== 'super_admin') {
            JsonResponse::error($message, 403, ['code' => 'forbidden']);
        }
    }
}
