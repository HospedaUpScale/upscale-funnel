<?php

namespace App\Partners;

use PDO;

/**
 * Histórico (audit_log) das ações de parceiros. O AuditLog automático só olha /api/admin/*.php,
 * então as ações de /api/admin/v2/parceiro(s).php são gravadas aqui, na mesma tabela.
 * Nunca interrompe a ação se o histórico falhar.
 */
class Audit
{
    private static ?array $auth = null;

    public static function setActor(?array $auth): void
    {
        self::$auth = $auth;
    }

    public static function brl(float $v): string
    {
        return 'R$ ' . number_format($v, 2, ',', '.');
    }

    public static function log(PDO $pdo, string $entity, string $action, int|string|null $entityId, ?string $label, string $summary, array $details = [], ?int $workspaceId = null): void
    {
        try {
            $a = self::$auth ?? [];
            $userId = !empty($a['user_id']) ? (int)$a['user_id'] : null;
            $role = $a['role'] ?? null;
            $name = null;
            $email = null;
            if ($userId) {
                $st = $pdo->prepare('SELECT name, email FROM users WHERE id = ?');
                $st->execute([$userId]);
                if ($u = $st->fetch(PDO::FETCH_ASSOC)) { $name = $u['name']; $email = $u['email']; }
            } elseif ($role === 'super_admin') {
                $name = 'Master (conta principal)';
            } elseif (!empty($a['workspace'])) {
                $name = 'Token do workspace ' . $a['workspace']->name;
            } elseif (!self::$auth) {
                $name = 'Sistema';
            }
            $wsName = null;
            if ($workspaceId) {
                $st = $pdo->prepare('SELECT name FROM workspaces WHERE id = ?');
                $st->execute([$workspaceId]);
                $wsName = $st->fetchColumn() ?: null;
            }
            $now = date('Y-m-d H:i:s');
            $json = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $pdo->prepare('INSERT INTO audit_log (created_at, updated_at, actor_user_id, actor_name, actor_email, actor_role, workspace_id, workspace_name, entity, action, entity_id, entity_label, summary, details, ip)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$now, $now, $userId, $name, $email, $role, $workspaceId, $wsName, 'parceiros-' . $entity, $action,
                    $entityId !== null ? (string)$entityId : null, $label, mb_substr(trim(($name ?: 'Alguém') . ' ' . $summary), 0, 500),
                    $json !== false ? substr($json, 0, 20000) : null, $_SERVER['REMOTE_ADDR'] ?? null]);
        } catch (\Throwable $e) {
            // histórico nunca quebra a ação
        }
    }
}
