<?php

namespace App\Alerts;

use PDO;

/**
 * Leitura e ações do painel sobre os alertas (listar, contar, marcar visto, resolver).
 * $scope = null vê todos os clientes; um array limita aos workspace_ids dele
 * (alertas sem cliente, da agência toda, só aparecem para quem vê tudo).
 */
class AlertStore
{
    public function __construct(private PDO $pdo)
    {
    }

    private static function scopeSql(?array $scope, array &$args, string $col = 'a.workspace_id'): string
    {
        if ($scope === null) return '';
        $scope = array_values(array_unique(array_map('intval', $scope)));
        if (!$scope) return ' AND 1 = 0';
        array_push($args, ...$scope);
        return " AND $col IN (" . implode(',', array_fill(0, count($scope), '?')) . ')';
    }

    /**
     * @param array{status?: string, severity?: string, workspace_id?: int, limit?: int, offset?: int} $f
     */
    public function list(array $f, ?array $scope): array
    {
        $resolved = ($f['status'] ?? 'abertos') === 'resolvidos';
        $args = [];
        $sql = 'SELECT a.*, w.name AS workspace_name FROM alerts a LEFT JOIN workspaces w ON w.id = a.workspace_id WHERE '
            . ($resolved ? "a.status = 'resolvido'" : "a.status <> 'resolvido'");
        if (!empty($f['severity']) && in_array($f['severity'], Rule::SEVERITIES, true)) { $sql .= ' AND a.severity = ?'; $args[] = $f['severity']; }
        if (!empty($f['workspace_id'])) { $sql .= ' AND a.workspace_id = ?'; $args[] = (int)$f['workspace_id']; }
        if (!empty($f['since']) && !empty($f['until'])) { $sql .= ' AND a.last_seen_at >= ? AND a.last_seen_at < ?'; $args[] = $f['since']; $args[] = $f['until']; }
        $sql .= self::scopeSql($scope, $args);
        $sql .= $resolved
            ? ' ORDER BY a.resolved_at DESC, a.id DESC'
            : " ORDER BY CASE a.severity WHEN 'critico' THEN 0 WHEN 'atencao' THEN 1 ELSE 2 END, a.last_seen_at DESC, a.id DESC";
        $limit = max(1, min(500, (int)($f['limit'] ?? 200)));
        $offset = max(0, (int)($f['offset'] ?? 0));
        $sql .= " LIMIT $limit OFFSET $offset";
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return array_map([self::class, 'present'], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function present(array $a): array
    {
        return [
            'id'             => (int)$a['id'],
            'rule'           => $a['rule_key'],
            'workspace_id'   => $a['workspace_id'] !== null ? (int)$a['workspace_id'] : null,
            'workspace_name' => $a['workspace_name'] ?? null,
            'title'          => $a['title'],
            'detail'         => $a['detail'],
            'severity'       => $a['severity'],
            'status'         => $a['status'],
            'action_label'   => $a['action_label'],
            'action_url'     => $a['action_url'],
            'occurrences'    => (int)$a['occurrences'],
            'first_seen_at'  => Engine::iso($a['first_seen_at']),
            'last_seen_at'   => Engine::iso($a['last_seen_at']),
            'seen_by'        => $a['seen_by'],
            'seen_at'        => Engine::iso($a['seen_at']),
            'resolved_by'    => $a['resolved_by'],
            'resolved_at'    => Engine::iso($a['resolved_at']),
            'notified'       => !empty($a['notified_at']),
        ];
    }

    /** Números do topo: abertos por gravidade e resolvidos nos últimos 7 dias. */
    public function counts(?array $scope): array
    {
        $args = [];
        $st = $this->pdo->prepare("SELECT a.severity, COUNT(*) AS n, SUM(CASE WHEN a.status = 'aberto' THEN 1 ELSE 0 END) AS novos
            FROM alerts a WHERE a.status <> 'resolvido'" . self::scopeSql($scope, $args) . ' GROUP BY a.severity');
        $st->execute($args);
        $out = ['critico' => 0, 'atencao' => 0, 'aviso' => 0, 'abertos' => 0, 'novos' => 0, 'resolvidos_7d' => 0];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($out[$r['severity']])) $out[$r['severity']] = (int)$r['n'];
            $out['abertos'] += (int)$r['n'];
            $out['novos'] += (int)$r['novos'];
        }
        $args = [gmdate('Y-m-d H:i:s', time() - 7 * 86400)];
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM alerts a WHERE a.status = 'resolvido' AND a.resolved_at >= ?" . self::scopeSql($scope, $args));
        $st->execute($args);
        $out['resolvidos_7d'] = (int)$st->fetchColumn();
        return $out;
    }

    /** Para o número vermelho do menu (shell.js → me.badges.alerts): críticos não resolvidos. */
    public function badge(?array $scope): int
    {
        $args = [];
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM alerts a WHERE a.status <> 'resolvido' AND a.severity = 'critico'" . self::scopeSql($scope, $args));
        $st->execute($args);
        return (int)$st->fetchColumn();
    }

    public function find(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT a.*, w.name AS workspace_name FROM alerts a LEFT JOIN workspaces w ON w.id = a.workspace_id WHERE a.id = ?');
        $st->execute([$id]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        return $a ?: null;
    }

    /** Marca como visto (só os que estão abertos e dentro do escopo). Devolve quantos mudaram. */
    public function markSeen(array $ids, string $by, ?array $scope): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) return 0;
        $args = [mb_substr($by, 0, 190), gmdate('Y-m-d H:i:s')];
        array_push($args, ...$ids);
        $sql = "UPDATE alerts SET status = 'visto', seen_by = ?, seen_at = ? WHERE status = 'aberto' AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')'
            . self::scopeSql($scope, $args, 'workspace_id');
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->rowCount();
    }

    /** Resolve à mão. Não reabre durante o silêncio do motor, mesmo se a condição continuar. */
    public function resolve(int $id, string $by, ?array $scope): bool
    {
        $args = [mb_substr($by, 0, 190), gmdate('Y-m-d H:i:s'), $id];
        $sql = "UPDATE alerts SET status = 'resolvido', resolved_by = ?, resolved_at = ? WHERE id = ? AND status <> 'resolvido'" . self::scopeSql($scope, $args, 'workspace_id');
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->rowCount() > 0;
    }

    /** Horário (ISO) da última rodada do motor, para o painel mostrar "checado há X min". */
    public function lastRun(): ?string
    {
        try {
            return Engine::iso($this->pdo->query('SELECT MAX(last_run_at) FROM alert_rules')->fetchColumn() ?: null);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
