<?php

namespace App\Hub;

use App\Auth\Access;
use App\Repositories\UserRepository;
use PDO;

/**
 * Equipe da agência (frente 1 do upScale 2.0): super admins, gestores de contas e operadores,
 * clientes atribuídos e último acesso. Quem é super admin continua vindo do vínculo super_admin
 * no workspace administrativo (regra do UserRepository); os papéis novos ficam em team_members.
 */
final class Team
{
    public const ROLES = ['super_admin', 'account_manager', 'operator'];

    public function __construct(private PDO $pdo) {}

    /** Registra o último acesso (chamado no login). Nunca quebra o login. */
    public static function touchLogin(PDO $pdo, int $userId): void
    {
        if ($userId <= 0) return;
        try {
            $now = date('Y-m-d H:i:s');
            $st = $pdo->prepare('SELECT 1 FROM team_members WHERE user_id = ?');
            $st->execute([$userId]);
            if ($st->fetchColumn()) {
                $pdo->prepare('UPDATE team_members SET last_login_at = ? WHERE user_id = ?')->execute([$now, $userId]);
            } else {
                $pdo->prepare('INSERT INTO team_members (user_id, role, last_login_at) VALUES (?, NULL, ?)')->execute([$userId, $now]);
            }
        } catch (\Throwable $e) {
            // tabela ainda não migrada ou corrida de inserção: o login segue normalmente
        }
    }

    private function adminWorkspaceId(): ?int
    {
        return (new UserRepository($this->pdo))->adminWorkspaceId();
    }

    /** ids dos usuários super admin (mesma regra do login). */
    public function superAdminIds(): array
    {
        $adminWs = $this->adminWorkspaceId();
        $sql = "SELECT DISTINCT m.user_id FROM workspace_memberships m INNER JOIN workspaces w ON w.id = m.workspace_id WHERE m.role = 'super_admin'"
            . ($adminWs ? " AND w.type = 'super_admin'" : '');
        return array_map('intval', $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    }

    public function roleOf(int $userId): ?string
    {
        if (in_array($userId, $this->superAdminIds(), true)) return 'super_admin';
        return Access::teamRole($this->pdo, $userId);
    }

    /** Clientes que podem ser atribuídos (tudo menos o workspace administrativo). */
    public function clients(): array
    {
        $rows = $this->pdo->query("SELECT id, name, slug, type, status, custom_domain FROM workspaces WHERE type <> 'super_admin' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn($r) => [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'slug' => $r['slug'],
            'type' => $r['type'],
            'status' => $r['status'],
            'domain' => $r['custom_domain'],
        ], $rows);
    }

    public function list(): array
    {
        $roles = [];
        foreach ($this->superAdminIds() as $id) $roles[$id] = 'super_admin';
        $lastLogin = [];
        foreach ($this->pdo->query('SELECT user_id, role, last_login_at FROM team_members')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $uid = (int) $r['user_id'];
            $lastLogin[$uid] = $r['last_login_at'];
            if (!isset($roles[$uid]) && Access::isTeamRole($r['role'])) $roles[$uid] = $r['role'];
        }
        if (!$roles) return [];

        $ids = array_keys($roles);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $this->pdo->prepare("SELECT id, name, email, created_at, CASE WHEN password_hash IS NOT NULL AND password_hash <> '' THEN 1 ELSE 0 END AS has_password FROM users WHERE id IN ($in)");
        $st->execute($ids);
        $users = $st->fetchAll(PDO::FETCH_ASSOC);

        $st = $this->pdo->prepare("SELECT a.user_id, w.id, w.name FROM team_assignments a INNER JOIN workspaces w ON w.id = a.workspace_id WHERE a.user_id IN ($in) ORDER BY w.name ASC");
        $st->execute($ids);
        $assigned = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $assigned[(int) $r['user_id']][] = ['id' => (int) $r['id'], 'name' => $r['name']];
        }

        // Último acesso: o registro do login; sem ele, a sessão mais recente ainda guardada.
        $sessions = [];
        try {
            $st = $this->pdo->prepare("SELECT user_id, MAX(created_at) AS last_at FROM admin_sessions WHERE user_id IN ($in) GROUP BY user_id");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $sessions[(int) $r['user_id']] = $r['last_at'];
        } catch (\Throwable $e) {
        }

        $out = [];
        foreach ($users as $u) {
            $id = (int) $u['id'];
            $role = $roles[$id];
            $out[] = [
                'id' => $id,
                'name' => $u['name'],
                'email' => $u['email'],
                'role' => $role,
                'role_label' => Access::ROLE_LABELS[$role] ?? $role,
                'clients' => $role === 'super_admin' ? [] : ($assigned[$id] ?? []),
                'all_clients' => $role === 'super_admin',
                'last_access' => $lastLogin[$id] ?? ($sessions[$id] ?? null),
                'has_password' => (bool) $u['has_password'],
                'created_at' => $u['created_at'],
            ];
        }
        usort($out, fn($a, $b) => [array_search($a['role'], self::ROLES, true), strtolower((string) $a['name'])] <=> [array_search($b['role'], self::ROLES, true), strtolower((string) $b['name'])]);
        return $out;
    }

    /** Muda o papel. Devolve o papel final. Lança \InvalidArgumentException em pedido inválido. */
    public function setRole(int $userId, string $role): string
    {
        if (!in_array($role, self::ROLES, true)) throw new \InvalidArgumentException('Papel inválido.');
        if (!$this->userExists($userId)) throw new \InvalidArgumentException('Usuário não encontrado.');

        if ($role === 'super_admin') {
            $adminWs = $this->adminWorkspaceId();
            if (!$adminWs) throw new \InvalidArgumentException('Crie o workspace administrativo antes de adicionar super admins.');
            $st = $this->pdo->prepare('SELECT id FROM workspace_memberships WHERE workspace_id = ? AND user_id = ?');
            $st->execute([$adminWs, $userId]);
            if ($st->fetchColumn()) {
                $this->pdo->prepare("UPDATE workspace_memberships SET role = 'super_admin' WHERE workspace_id = ? AND user_id = ?")->execute([$adminWs, $userId]);
            } else {
                $this->pdo->prepare("INSERT INTO workspace_memberships (workspace_id, user_id, role) VALUES (?, ?, 'super_admin')")->execute([$adminWs, $userId]);
            }
            $this->upsertMember($userId, null);
            $this->pdo->prepare('DELETE FROM team_assignments WHERE user_id = ?')->execute([$userId]);
        } else {
            // Papel de equipe nunca convive com o super admin.
            $this->pdo->prepare("DELETE FROM workspace_memberships WHERE user_id = ? AND role = 'super_admin'")->execute([$userId]);
            $this->upsertMember($userId, $role);
        }
        Access::flush();
        return $role;
    }

    /**
     * Atribui clientes em lote. mode: add (soma), remove (tira) ou replace (fica só a lista).
     * Super admins são ignorados (já veem tudo). Devolve quantos membros foram alterados.
     */
    public function assign(array $userIds, array $workspaceIds, string $mode = 'add'): int
    {
        if (!in_array($mode, ['add', 'remove', 'replace'], true)) throw new \InvalidArgumentException('Modo inválido.');
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), fn($v) => $v > 0)));
        $wsIds = array_values(array_unique(array_filter(array_map('intval', $workspaceIds), fn($v) => $v > 0)));
        $valid = array_column($this->clients(), 'id');
        $wsIds = array_values(array_intersect($wsIds, $valid));
        if (!$userIds) throw new \InvalidArgumentException('Escolha ao menos uma pessoa da equipe.');
        if (!$wsIds && $mode !== 'replace') throw new \InvalidArgumentException('Escolha ao menos um cliente.');

        $changed = 0;
        foreach ($userIds as $uid) {
            if (Access::teamRole($this->pdo, $uid) === null) continue; // super admin ou fora da equipe
            if ($mode === 'replace') {
                $this->pdo->prepare('DELETE FROM team_assignments WHERE user_id = ?')->execute([$uid]);
            }
            foreach ($wsIds as $ws) {
                if ($mode === 'remove') {
                    $this->pdo->prepare('DELETE FROM team_assignments WHERE user_id = ? AND workspace_id = ?')->execute([$uid, $ws]);
                    continue;
                }
                $st = $this->pdo->prepare('SELECT 1 FROM team_assignments WHERE user_id = ? AND workspace_id = ?');
                $st->execute([$uid, $ws]);
                if (!$st->fetchColumn()) {
                    $this->pdo->prepare('INSERT INTO team_assignments (user_id, workspace_id) VALUES (?, ?)')->execute([$uid, $ws]);
                }
            }
            $changed++;
        }
        Access::flush();
        return $changed;
    }

    /**
     * Cria a pessoa (sem senha conhecida por ninguém: ela define pelo link do convite).
     * Devolve o id do usuário. A senha gerada pelo repositório é descartada aqui e nunca sai do servidor.
     */
    public function create(string $name, string $email, string $role, array $workspaceIds = []): int
    {
        $name = trim($name);
        $email = strtolower(trim($email));
        if ($name === '') throw new \InvalidArgumentException('Informe o nome.');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Informe um e-mail válido.');
        if (!in_array($role, self::ROLES, true)) throw new \InvalidArgumentException('Papel inválido.');
        $users = new UserRepository($this->pdo);
        if ($users->findByEmail($email)) throw new \InvalidArgumentException('Este e-mail já tem acesso ao upScale. Use outro e-mail.');
        if ($role === 'super_admin' && !$users->adminWorkspaceId()) throw new \InvalidArgumentException('Crie o workspace administrativo antes de adicionar super admins.');

        $created = $users->createGlobalUser($name, $email, null, null, []);
        unset($created['password']);
        $userId = (int) $created['id'];
        $this->setRole($userId, $role);
        if ($role !== 'super_admin' && $workspaceIds) {
            $this->assign([$userId], $workspaceIds, 'replace');
        }
        return $userId;
    }

    public function userExists(int $userId): bool
    {
        if ($userId <= 0) return false;
        $st = $this->pdo->prepare('SELECT 1 FROM users WHERE id = ?');
        $st->execute([$userId]);
        return (bool) $st->fetchColumn();
    }

    public function emailOf(int $userId): ?string
    {
        $st = $this->pdo->prepare('SELECT email FROM users WHERE id = ?');
        $st->execute([$userId]);
        $e = $st->fetchColumn();
        return $e ? (string) $e : null;
    }

    private function upsertMember(int $userId, ?string $role): void
    {
        $now = date('Y-m-d H:i:s');
        $st = $this->pdo->prepare('SELECT 1 FROM team_members WHERE user_id = ?');
        $st->execute([$userId]);
        if ($st->fetchColumn()) {
            $this->pdo->prepare('UPDATE team_members SET role = ?, updated_at = ? WHERE user_id = ?')->execute([$role, $now, $userId]);
        } else {
            $this->pdo->prepare('INSERT INTO team_members (user_id, role, updated_at) VALUES (?, ?, ?)')->execute([$userId, $role, $now]);
        }
    }
}
