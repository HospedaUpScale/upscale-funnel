<?php

namespace App\Hub;

use App\Auth\Access;
use PDO;

/**
 * Números do menu do hub/v2: alertas abertos (tabela alerts, frente 5) e grupos de erro novos
 * (tabela error_groups, frente 6), sempre no escopo de clientes de quem pergunta.
 * Tabela que ainda não existe (ou com colunas diferentes) conta 0: o menu nunca quebra.
 */
final class Badges
{
    /** Combinado com as frentes 5 e 6: coluna de status e valor que conta no menu. */
    public const SOURCES = [
        'alerts' => ['table' => 'alerts', 'status' => ['aberto']],       // migration 0047 (aberto|visto|resolvido)
        'errors' => ['table' => 'error_groups', 'status' => ['novo']],   // migration 0048 (novo|investigando|resolvido|ignorado)
        'health' => ['table' => 'health_checks', 'status' => ['fail']],  // migration 0057 (ok|warn|fail): conferências com problema
    ];

    public static function count(PDO $pdo, array $auth): array
    {
        $out = [];
        foreach (self::SOURCES as $key => $src) {
            $out[$key] = self::countOne($pdo, $auth, $src['table'], $src['status']);
        }
        if (($auth['role'] ?? '') === 'super_admin') $out['approvals'] = \App\Approvals\SecondApproval::countPending($pdo);
        return $out;
    }

    private static function countOne(PDO $pdo, array $auth, string $table, array $statuses): int
    {
        if (!self::tableExists($pdo, $table)) {
            return 0;
        }
        try {
            [$scope, $params] = Access::scopeSql($pdo, $auth, 'workspace_id');
            if ($scope === '1=0') {
                return 0;
            }
            $in = implode(',', array_fill(0, count($statuses), '?'));
            $st = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE status IN ({$in}) AND {$scope}");
            $st->execute(array_merge($statuses, $params));
            return (int) $st->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** Funciona em MySQL e SQLite. Só aceita nomes simples (sem SQL do usuário). */
    public static function tableExists(PDO $pdo, string $table): bool
    {
        if (!preg_match('/\A[a-z_][a-z0-9_]*\z/i', $table)) {
            return false;
        }
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
            } else {
                $st = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
            }
            $st->execute([$table]);
            return (int) $st->fetchColumn() > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
