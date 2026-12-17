<?php

namespace App\Crm;

use App\Billing\SalesLedger;
use App\Metrics\EventCounts;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Números de vendas do CRM, calculados barato e em lote (poucas consultas agrupadas por
 * workspace), das mesmas fontes de api/admin/metrics.php:
 *   - vendas = pedidos pagos das nossas páginas (orders.status = 'paid', valor do upsell),
 *     sem Pix simulado (pix_paid com source pix_test/manual_test), no dia de Brasília;
 *   - Pix gerado = pedidos criados; Pix pago = pedidos pagos;
 *   - visitas = conversion_events 'view'; compras da rifa = order_access_tokens.
 * Quando a frente 2 publicar src/Metrics/, dá para trocar estas consultas pelas dela sem mudar a tela.
 */
class ClientStats
{
    public const DAYS = 28;      // janela total: 7 dias atuais + 3 semanas de média
    public const SPARK_DAYS = 14;

    /** @var array<string,bool> */
    private array $tables = [];

    public function __construct(private PDO $pdo, private ?DateTimeImmutable $now = null)
    {
        $this->now = $now ?? new DateTimeImmutable('now', new DateTimeZone(SalesLedger::TZ));
    }

    /** Agora em UTC no formato do banco. */
    public function nowUtc(): string
    {
        return $this->now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public function today(): string
    {
        return $this->now->setTimezone(new DateTimeZone(SalesLedger::TZ))->format('Y-m-d');
    }

    /** Dias (Brasília) do mais antigo ao de hoje. */
    public function days(int $n): array
    {
        $today = new DateTimeImmutable($this->today());
        $out = [];
        for ($i = $n - 1; $i >= 0; $i--) $out[] = $today->modify("-{$i} days")->format('Y-m-d');
        return $out;
    }

    /**
     * @return array<int,array> por workspace: daily (28 dias), spark (14), sales_today, sales_7d,
     *   sales_prev_weekly_avg, delta_pct, pix_generated_7d, pix_paid_7d, pix_rate_7d, alerts_*.
     */
    public function forWorkspaces(array $workspaceIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $workspaceIds))));
        $days = $this->days(self::DAYS);
        $out = [];
        foreach ($ids as $id) $out[$id] = ['daily' => array_fill_keys($days, 0.0), 'paid_daily' => array_fill_keys($days, 0), 'pix_generated_7d' => 0, 'pix_paid_7d' => 0];
        if (!$ids) return [];

        [$startUtc, $endUtc] = SalesLedger::utcBounds($days[0], end($days));
        $first7 = $days[self::DAYS - 7];
        [$start7Utc] = SalesLedger::utcBounds($first7, end($days));
        $local = $this->localDayExpr('COALESCE(o.paid_at, o.created_at)');
        $notTest = $this->notTestSql('o');

        $source = 'orders';
        if ($this->metricsFresh()) {
            // Frente 2: números já somados (metrics_daily), sem varrer pedidos.
            $source = 'metrics';
            foreach (\App\Metrics\Metrics::dailyByWorkspace($this->pdo, $ids, $days[0], end($days)) as $ws => $byDay) {
                if (!isset($out[$ws])) continue;
                foreach ($byDay as $d => $r) {
                    if (!isset($out[$ws]['daily'][$d])) continue;
                    $out[$ws]['daily'][$d] += (float)$r['pages_revenue'];
                    $out[$ws]['paid_daily'][$d] += (int)$r['pix_paid'];
                    if ($d >= $first7) {
                        $out[$ws]['pix_generated_7d'] += (int)$r['pix_generated'];
                        $out[$ws]['pix_paid_7d'] += (int)$r['pix_paid'];
                    }
                }
            }
        }
        foreach ($source === 'orders' ? array_chunk($ids, 400) : [] as $chunk) {
            $in = ClientProfileRepository::marks($chunk);
            // Vendas pagas por dia (Brasília).
            $st = $this->pdo->prepare("SELECT o.workspace_id AS ws, $local AS d, COUNT(*) AS n,
                    COALESCE(SUM(CASE WHEN o.upsell_amount > 0 THEN o.upsell_amount ELSE o.total_amount END), 0) AS v
                FROM orders o WHERE o.status = 'paid' AND COALESCE(o.paid_at, o.created_at) >= ? AND COALESCE(o.paid_at, o.created_at) < ?
                AND o.workspace_id IN ($in) $notTest GROUP BY o.workspace_id, $local");
            $st->execute(array_merge([$startUtc, $endUtc], $chunk));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ws = (int)$r['ws']; $d = substr((string)$r['d'], 0, 10);
                if (!isset($out[$ws]['daily'][$d])) continue;
                $out[$ws]['daily'][$d] += (float)$r['v'];
                $out[$ws]['paid_daily'][$d] += (int)$r['n'];
            }
            // Pix gerado x pago nos últimos 7 dias (pelo dia em que o Pix foi gerado).
            $st = $this->pdo->prepare("SELECT o.workspace_id AS ws, COUNT(*) AS gen, SUM(CASE WHEN o.status = 'paid' THEN 1 ELSE 0 END) AS paid
                FROM orders o WHERE o.created_at >= ? AND o.created_at < ? AND o.workspace_id IN ($in) $notTest GROUP BY o.workspace_id");
            $st->execute(array_merge([$start7Utc, $endUtc], $chunk));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(int)$r['ws']]['pix_generated_7d'] = (int)$r['gen'];
                $out[(int)$r['ws']]['pix_paid_7d'] = (int)$r['paid'];
            }
        }

        $alerts = $this->openAlertCounts($ids);
        foreach ($out as $ws => &$s) {
            $vals = array_values($s['daily']);
            $s['daily'] = array_map(fn($v) => round($v, 2), $s['daily']);
            $s['spark'] = array_map(fn($v) => round($v, 2), array_slice($vals, -self::SPARK_DAYS));
            $s['sales_today'] = round(end($vals), 2);
            $s['sales_7d'] = round(array_sum(array_slice($vals, -7)), 2);
            $s['sales_prev_weekly_avg'] = round(array_sum(array_slice($vals, 0, self::DAYS - 7)) / 3, 2);
            $s['paid_7d'] = array_sum(array_slice(array_values($s['paid_daily']), -7));
            $s['delta_pct'] = HealthScore::deltaPct($s['sales_7d'], $s['sales_prev_weekly_avg']);
            $s['pix_rate_7d'] = $s['pix_generated_7d'] > 0 ? round($s['pix_paid_7d'] / $s['pix_generated_7d'] * 100, 1) : null;
            $s['source'] = $source;
            $s['alerts_available'] = $alerts['available'];
            $s['alerts_open'] = $alerts['counts'][$ws]['open'] ?? 0;
            $s['alerts_critical'] = $alerts['counts'][$ws]['critical'] ?? 0;
            unset($s['paid_daily']);
        }
        unset($s);
        return $out;
    }

    /** Usa as métricas da frente 2 quando o agregador rodou com sucesso nas últimas 2 horas. */
    private function metricsFresh(): bool
    {
        if (!class_exists(\App\Metrics\Metrics::class)) return false;
        $run = \App\Metrics\Metrics::lastRun($this->pdo);
        if (!$run || empty($run['ok_at'])) return false;
        return strtotime($run['ok_at'] . ' UTC') >= $this->now->getTimestamp() - 7200;
    }

    /**
     * Funil de hoje: visitaram (visitas na oferta), geraram Pix, pagaram, aceitaram upsell
     * (compradores que pagaram mais de uma oferta no dia) e entraram no VIP (só quando houver medição).
     */
    public function funnelToday(int $workspaceId): array
    {
        [$s, $e] = SalesLedger::utcBounds($this->today(), $this->today());
        $views = $this->views($workspaceId, $s, $e);
        $notTest = $this->notTestSql('o');
        $gen = $this->scalar("SELECT COUNT(*) FROM orders o WHERE o.workspace_id = ? AND o.created_at >= ? AND o.created_at < ? $notTest", [$workspaceId, $s, $e]);
        $paid = $this->scalar("SELECT COUNT(*) FROM orders o WHERE o.workspace_id = ? AND o.status = 'paid' AND COALESCE(o.paid_at, o.created_at) >= ? AND COALESCE(o.paid_at, o.created_at) < ? $notTest", [$workspaceId, $s, $e]);
        $upsell = $this->scalar("SELECT COUNT(*) FROM (SELECT o.customer_id FROM orders o WHERE o.workspace_id = ? AND o.status = 'paid' AND o.customer_id IS NOT NULL
            AND COALESCE(o.paid_at, o.created_at) >= ? AND COALESCE(o.paid_at, o.created_at) < ? $notTest GROUP BY o.customer_id HAVING COUNT(*) > 1) t", [$workspaceId, $s, $e]);
        $vip = $this->scalar("SELECT COUNT(*) FROM conversion_events WHERE workspace_id = ? AND event_name IN ('vip_join', 'community_join') AND created_at >= ? AND created_at < ?", [$workspaceId, $s, $e], null);
        return [
            ['key' => 'views', 'label' => 'Visitaram', 'value' => $views],
            ['key' => 'pix_generated', 'label' => 'Geraram Pix', 'value' => $gen],
            ['key' => 'paid', 'label' => 'Pagaram', 'value' => $paid],
            ['key' => 'upsell', 'label' => 'Aceitaram upsell', 'value' => $upsell],
            ['key' => 'vip', 'label' => 'Entraram no VIP', 'value' => $vip ?: null],
        ];
    }

    /** Aceite do booster nos últimos 7 dias: compradores da rifa que pagaram o booster ÷ compradores da rifa. */
    public function boosterAcceptance(int $workspaceId): array
    {
        $days = $this->days(7);
        [$s, $e] = SalesLedger::utcBounds($days[0], end($days));
        try {
            $st = $this->pdo->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(upsell_converted), 0) AS c FROM order_access_tokens WHERE workspace_id = ? AND is_paid = 1 AND created_at >= ? AND created_at < ?');
            $st->execute([$workspaceId, $s, $e]);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'c' => 0];
        } catch (\PDOException $ex) {
            $r = ['n' => 0, 'c' => 0];
        }
        $n = (int)$r['n']; $c = (int)$r['c'];
        return ['buyers' => $n, 'accepted' => $c, 'rate' => $n > 0 ? round($c / $n * 100, 1) : null];
    }

    /** Edições de página registradas no histórico (audit_log) para o workspace. */
    public function pageEdits(int $workspaceId, int $limit = 30): array
    {
        try {
            $st = $this->pdo->prepare("SELECT id, created_at, updated_at, actor_name, actor_email, entity, action, entity_id, entity_label, summary, repeat_count
                FROM audit_log WHERE workspace_id = ? AND entity IN ('funnels', 'visual-editor', 'offer', 'offer-flow', 'campaigns', 'campaign-identity', 'domains', 'estudio')
                ORDER BY updated_at DESC, id DESC LIMIT " . max(1, min(200, $limit)));
            $st->execute([$workspaceId]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];
        }
    }

    /**
     * Conversão (pagos ÷ visitas) do momento da edição até agora, contra os 7 dias antes da edição.
     * @return array{before:?float, after:?float, change_pct:?float, views_after:int}
     */
    public function conversionAround(int $workspaceId, string $editAtUtc): array
    {
        $edit = new DateTimeImmutable($editAtUtc, new DateTimeZone('UTC'));
        $before = $edit->modify('-7 days')->format('Y-m-d H:i:s');
        $at = $edit->format('Y-m-d H:i:s');
        $nowUtc = $this->now->setTimezone(new DateTimeZone('UTC'))->modify('+1 minute')->format('Y-m-d H:i:s');
        $notTest = $this->notTestSql('o');
        $rate = function (string $from, string $to) use ($workspaceId, $notTest): array {
            $v = $this->views($workspaceId, $from, $to);
            $p = $this->scalar("SELECT COUNT(*) FROM orders o WHERE o.workspace_id = ? AND o.status = 'paid' AND COALESCE(o.paid_at, o.created_at) >= ? AND COALESCE(o.paid_at, o.created_at) < ? $notTest", [$workspaceId, $from, $to]);
            return [$v, $v > 0 ? $p / $v * 100 : null];
        };
        [, $rb] = $rate($before, $at);
        [$va, $ra] = $rate($at, $nowUtc);
        $change = ($rb !== null && $rb > 0 && $ra !== null) ? round(($ra - $rb) / $rb * 100, 1) : null;
        return ['before' => $rb !== null ? round($rb, 2) : null, 'after' => $ra !== null ? round($ra, 2) : null, 'change_pct' => $change, 'views_after' => $va];
    }

    /**
     * Alertas (frente 5, tabela alerts) e erros (frente 6, tabela error_groups) abertos por workspace.
     * Aberto: alerta 'aberto'/'visto'; erro 'novo'/'investigando'. Crítico: alerta 'critico'; erro 'critical'.
     * available = false quando nenhuma das duas tabelas existe (a saúde redistribui o peso).
     */
    public function openAlertCounts(array $ids): array
    {
        $counts = [];
        $available = false;
        $sources = [
            'alerts' => "SELECT workspace_id AS ws, COUNT(*) AS n, SUM(CASE WHEN severity = 'critico' THEN 1 ELSE 0 END) AS c
                FROM alerts WHERE status IN ('aberto', 'visto') AND workspace_id IN (%s) GROUP BY workspace_id",
            'error_groups' => "SELECT workspace_id AS ws, COUNT(*) AS n, SUM(CASE WHEN severity = 'critical' THEN 1 ELSE 0 END) AS c
                FROM error_groups WHERE status IN ('novo', 'investigando') AND workspace_id IN (%s) GROUP BY workspace_id",
        ];
        foreach ($sources as $table => $sql) {
            if (!$ids || !$this->hasTable($table)) continue;
            $available = true;
            foreach (array_chunk($ids, 400) as $chunk) {
                try {
                    $st = $this->pdo->prepare(sprintf($sql, ClientProfileRepository::marks($chunk)));
                    $st->execute($chunk);
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $w = (int)$r['ws'];
                        $counts[$w]['open'] = ($counts[$w]['open'] ?? 0) + (int)$r['n'];
                        $counts[$w]['critical'] = ($counts[$w]['critical'] ?? 0) + (int)$r['c'];
                    }
                } catch (\PDOException $e) {
                }
            }
        }
        return ['available' => $available, 'counts' => $counts];
    }

    /** Alertas e erros abertos do workspace (faixa crítica e linha do tempo). Críticos primeiro. */
    public function openAlerts(int $workspaceId, int $limit = 20): array
    {
        $out = [];
        $limit = max(1, min(100, $limit));
        if ($this->hasTable('alerts')) {
            try {
                $st = $this->pdo->prepare("SELECT id, title, detail, severity, first_seen_at, created_at FROM alerts
                    WHERE workspace_id = ? AND status IN ('aberto', 'visto') ORDER BY CASE WHEN severity = 'critico' THEN 0 ELSE 1 END, id DESC LIMIT $limit");
                $st->execute([$workspaceId]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $out[] = ['id' => (int)$r['id'], 'source' => 'alert', 'title' => (string)$r['title'], 'detail' => (string)($r['detail'] ?? ''),
                        'critical' => $r['severity'] === 'critico', 'created_at' => (string)($r['first_seen_at'] ?: $r['created_at'])];
                }
            } catch (\PDOException $e) {
            }
        }
        if ($this->hasTable('error_groups')) {
            try {
                $st = $this->pdo->prepare("SELECT id, title, severity, occurrences, first_seen_at FROM error_groups
                    WHERE workspace_id = ? AND status IN ('novo', 'investigando') ORDER BY last_seen_at DESC LIMIT $limit");
                $st->execute([$workspaceId]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $out[] = ['id' => (int)$r['id'], 'source' => 'error', 'title' => 'Erro: ' . $r['title'],
                        'detail' => (int)$r['occurrences'] . ' ocorrência(s)', 'critical' => $r['severity'] === 'critical', 'created_at' => (string)$r['first_seen_at']];
                }
            } catch (\PDOException $e) {
            }
        }
        return $out;
    }

    public function hasTable(string $table): bool
    {
        if (!isset($this->tables[$table])) {
            try {
                $this->pdo->query("SELECT 1 FROM $table LIMIT 1");
                $this->tables[$table] = true;
            } catch (\PDOException $e) {
                $this->tables[$table] = false;
            }
        }
        return $this->tables[$table];
    }

    private function views(int $workspaceId, string $from, string $to): int
    {
        try {
            return EventCounts::total($this->pdo, $workspaceId, 'view', $from, $to);
        } catch (\PDOException $e) {
            return 0;
        }
    }

    private function scalar(string $sql, array $args, ?int $default = 0): ?int
    {
        try {
            $st = $this->pdo->prepare($sql);
            $st->execute($args);
            return (int)$st->fetchColumn();
        } catch (\PDOException $e) {
            return $default;
        }
    }

    /** Dia de Brasília (UTC−3, sem horário de verão desde 2019) a partir do horário gravado em UTC. */
    private function localDayExpr(string $col): string
    {
        return $this->driver() === 'mysql' ? "DATE(DATE_SUB($col, INTERVAL 3 HOUR))" : "date(datetime($col, '-3 hours'))";
    }

    /** Exclui pedidos pagos por Pix simulado (mesma regra do SalesLedger). */
    private function notTestSql(string $alias): string
    {
        return "AND NOT EXISTS (SELECT 1 FROM conversion_events ce WHERE ce.workspace_id = $alias.workspace_id AND ce.order_id = $alias.id
            AND ce.event_name = 'pix_paid' AND (ce.metadata LIKE '%\"source\":\"pix_test\"%' OR ce.metadata LIKE '%\"source\":\"manual_test\"%'))";
    }

    private function driver(): string
    {
        return (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }
}
