<?php

namespace Tests\Unit;

use App\Metrics\Aggregator;
use App\Metrics\Metrics;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Tests\TestCase;

/** Frente 2: agregador de métricas (metrics_daily / metrics_hourly) e leitura pela classe Metrics. */
class MetricsAggregatorTest extends TestCase
{
    private function db(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        foreach (['0008_orders', '0010_conversion_events', '0015_order_tokens_and_bonuses', '0041_billing', '0045_metrics'] as $m) {
            $pdo->exec(file_get_contents(__DIR__ . '/../../migrations/' . $m . '.sqlite.sql'));
        }
        foreach (['offer_id', 'campaign_id', 'funnel_id'] as $c) $pdo->exec("ALTER TABLE conversion_events ADD COLUMN $c INTEGER NULL"); // 0027
        return $pdo;
    }

    /** "Agora" fixo: 10/12/2026 15:20 em Brasília (18:20 UTC). */
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-10 15:20:00', new DateTimeZone('America/Sao_Paulo'));
    }

    private function raffle(PDO $pdo, int $ws, string $ext, float $amount, string $utc): void
    {
        $pdo->prepare('INSERT INTO order_access_tokens (token, workspace_id, external_order_id, base_amount, is_paid, expires_at, created_at) VALUES (?, ?, ?, ?, 1, ?, ?)')
            ->execute([bin2hex(random_bytes(6)), $ws, $ext, $amount, $utc, $utc]);
    }

    private function order(PDO $pdo, int $ws, float $upsell, string $utc, float $total = 0, string $status = 'paid'): int
    {
        $pdo->prepare('INSERT INTO orders (workspace_id, status, upsell_amount, total_amount, paid_at, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$ws, $status, $upsell, $total, $status === 'paid' ? $utc : null, $utc]);
        return (int)$pdo->lastInsertId();
    }

    private function event(PDO $pdo, int $ws, string $name, string $utc, ?int $orderId = null, ?array $meta = null): void
    {
        $pdo->prepare('INSERT INTO conversion_events (workspace_id, order_id, event_name, metadata, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$ws, $orderId, $name, $meta ? json_encode($meta) : null, $utc]);
    }

    private function seed(PDO $pdo): void
    {
        // Cliente 4 (comissão 12%): hoje (10/12 Brasília).
        $pdo->exec("INSERT INTO billing_accounts (workspace_id, commission_pct) VALUES (4, 12)");
        $this->raffle($pdo, 4, 'A1', 50, '2026-12-10 13:05:00');      // 10h Brasília
        $this->raffle($pdo, 4, 'A1', 50, '2026-12-10 13:06:00');      // mesmo pedido da rifa: não conta de novo
        $this->raffle($pdo, 4, 'A2', 30, '2026-12-10 17:40:00');      // 14h
        $this->order($pdo, 4, 100, '2026-12-10 13:10:00');           // 10h
        $this->order($pdo, 4, 0, '2026-12-10 17:45:00', 40);          // sem upsell_amount: usa total_amount
        $test = $this->order($pdo, 4, 999, '2026-12-10 17:50:00');    // Pix simulado: fora
        $this->event($pdo, 4, 'pix_paid', '2026-12-10 17:50:00', $test, ['source' => 'pix_test']);
        $this->order($pdo, 4, 70, '2026-12-10 17:55:00', 0, 'pending'); // não pago: fora
        foreach (['13:00', '13:01', '17:30'] as $t) $this->event($pdo, 4, 'view', "2026-12-10 $t:00");
        foreach (['13:02', '17:31', '17:32', '17:33'] as $t) $this->event($pdo, 4, 'pix_generated', "2026-12-10 $t:00");
        // 02:30 UTC de 10/12 = 23h30 de 09/12 em Brasília.
        $this->order($pdo, 4, 20, '2026-12-10 02:30:00');
        // Cliente 7 (sem plano cadastrado), ontem.
        $this->order($pdo, 7, 200, '2026-12-09 20:00:00');
        $this->raffle($pdo, 7, 'B1', 25, '2026-12-09 20:01:00');
    }

    public function testDefinitionsMatchTheCurrentPanel(): void
    {
        $pdo = $this->db();
        $this->seed($pdo);
        $r = (new Aggregator($pdo, $this->now()))->runRecent();
        $this->assertEquals('2026-12-09', $r['from']);
        $this->assertEquals('2026-12-10', $r['to']);

        $d = $pdo->query("SELECT * FROM metrics_daily WHERE workspace_id = 4 AND day = '2026-12-10'")->fetch();
        $this->assertEquals(2, (int)$d['raffle_sales'], 'Um pedido da rifa conta uma vez');
        $this->assertEquals(80.0, (float)$d['raffle_revenue']);
        $this->assertEquals(2, (int)$d['pix_paid'], 'Sem Pix simulado e sem pedido pendente');
        $this->assertEquals(140.0, (float)$d['pages_revenue'], '100 + 40 (total_amount quando não há upsell_amount)');
        $this->assertEquals(16.8, (float)$d['agency_revenue'], '12% de 140');
        $this->assertEquals(3, (int)$d['offer_views']);
        $this->assertEquals(4, (int)$d['pix_generated']);
        $this->assertEquals(100.0, (float)$d['accept_rate'], '2 Pix pagos / 2 vendas da rifa');

        $y = $pdo->query("SELECT * FROM metrics_daily WHERE workspace_id = 4 AND day = '2026-12-09'")->fetch();
        $this->assertEquals(20.0, (float)$y['pages_revenue'], '02:30 UTC cai no dia anterior em Brasília');
        $h = $pdo->query("SELECT hour FROM metrics_hourly WHERE workspace_id = 4 AND day = '2026-12-09'")->fetchColumn();
        $this->assertEquals(23, (int)$h);

        $c7 = $pdo->query("SELECT agency_revenue FROM metrics_daily WHERE workspace_id = 7 AND day = '2026-12-09'")->fetchColumn();
        $this->assertEquals(0.0, (float)$c7, 'Sem plano no financeiro: nenhuma % presumida (D-31)');

        $hours = Metrics::hourly($pdo, [4], '2026-12-10');
        $this->assertEquals(24, count($hours['hours']));
        $this->assertEquals(100.0, $hours['hours'][10]['pages_revenue']);
        $this->assertEquals(40.0, $hours['hours'][14]['pages_revenue']);
        $this->assertEquals(1, $hours['hours'][10]['pix_generated']);
        $this->assertEquals(3, $hours['hours'][14]['pix_generated']);
    }

    public function testRunIsIdempotentAndOnlyTouchesItsDays(): void
    {
        $pdo = $this->db();
        $this->seed($pdo);
        $agg = new Aggregator($pdo, $this->now());
        $pdo->exec("INSERT INTO metrics_daily (workspace_id, day, pages_revenue) VALUES (4, '2026-11-01', 555)");
        $agg->runRecent();
        $snap = $pdo->query('SELECT * FROM metrics_daily ORDER BY workspace_id, day')->fetchAll();
        $snapH = $pdo->query('SELECT * FROM metrics_hourly ORDER BY workspace_id, day, hour')->fetchAll();
        $agg->runRecent();
        $again = $pdo->query('SELECT * FROM metrics_daily ORDER BY workspace_id, day')->fetchAll();
        $strip = fn($rows) => array_map(function ($r) { unset($r['updated_at']); return $r; }, $rows);
        $this->assertEquals($strip($snap), $strip($again), 'Rodar de novo dá o mesmo resultado');
        $this->assertEquals($snapH, $pdo->query('SELECT * FROM metrics_hourly ORDER BY workspace_id, day, hour')->fetchAll());
        $this->assertEquals(555.0, (float)$pdo->query("SELECT pages_revenue FROM metrics_daily WHERE day = '2026-11-01'")->fetchColumn(), 'Dia fora do intervalo fica intacto');

        // Venda nova entra no recálculo; venda estornada sai.
        $this->order($pdo, 4, 60, '2026-12-10 18:00:00');
        $pdo->exec("UPDATE orders SET status = 'refunded' WHERE workspace_id = 7");
        $agg->runRecent();
        $this->assertEquals(200.0, Metrics::portfolio($pdo, [4], '2026-12-10', '2026-12-10')['totals']['pages_revenue']);
        $this->assertEquals(0, (int)$pdo->query("SELECT pix_paid FROM metrics_daily WHERE workspace_id = 7")->fetchColumn());
    }

    public function testReadApiFillsZerosAndSumsThePortfolio(): void
    {
        $pdo = $this->db();
        $this->seed($pdo);
        $this->order($pdo, 4, 10, '2026-12-01 15:00:00'); // 9 dias atrás (precisa do backfill)
        $agg = new Aggregator($pdo, $this->now());
        $r = $agg->backfill(12);
        $this->assertEquals('2026-11-29', $r['from']);

        $s = Metrics::series($pdo, 4, '2026-11-30', '2026-12-10');
        $this->assertEquals(11, count($s), 'Um item por dia, inclusive os sem venda');
        $this->assertEquals(0.0, $s[0]['pages_revenue']);
        $this->assertEquals(10.0, $s[1]['pages_revenue']);
        $this->assertEquals('2026-12-10', $s[10]['day']);

        $p = Metrics::portfolio($pdo, null, '2026-12-09', '2026-12-10');
        $this->assertEquals(360.0, $p['totals']['pages_revenue'], '140 + 20 (cliente 4) + 200 (cliente 7)');
        $this->assertEquals(16.8 + 2.4, $p['totals']['agency_revenue']);
        $this->assertEquals(4, $p['totals']['pix_paid']);
        $this->assertEquals(100.0, $p['totals']['pix_rate'], 'Pix pagos limitados a 100% dos gerados');
        $this->assertEquals([4, 7], array_keys($p['by_workspace']));
        $this->assertEquals(0.0, Metrics::portfolio($pdo, [], '2026-12-09', '2026-12-10')['totals']['pages_revenue'], 'Lista vazia = nenhum cliente');

        $until = Metrics::hoursUntil($pdo, [4], '2026-12-10', '2026-12-10', 12);
        $this->assertEquals(100.0, $until[4]['pages_revenue'], 'Até 12h só entra a venda das 10h');

        $run = Metrics::lastRun($pdo);
        $this->assertEquals('backfill', $run['mode']);
        $this->assertEquals(null, $run['error']);
        $this->assertEquals('2026-12-10 17:45:00', $run['last_page_sale_at']);
    }

    public function testOldHourlyRowsArePruned(): void
    {
        $pdo = $this->db();
        $pdo->exec("INSERT INTO metrics_hourly (workspace_id, day, hour, pages_revenue) VALUES (4, '2026-10-01', 10, 5), (4, '2026-12-01', 10, 5)");
        (new Aggregator($pdo, $this->now()))->runRecent();
        $days = $pdo->query('SELECT day FROM metrics_hourly ORDER BY day')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertEquals(['2026-12-01'], $days, 'Por hora guarda só os últimos ' . Aggregator::HOURLY_KEEP_DAYS . ' dias');
    }
}
