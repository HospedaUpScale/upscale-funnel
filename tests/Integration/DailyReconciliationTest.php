<?php

namespace Tests\Integration;

use App\Billing\DailyReconciliation;
use PDO;
use Tests\TestCase;

/**
 * Conciliação diária (plano 1.7): pago × entregue à rifa × comissão, por cliente e dia de Brasília.
 */
class DailyReconciliationTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static int $wsId = 0;

    protected function setUp(): void
    {
        if (self::$pdo) return;
        $root = realpath(__DIR__ . '/../..');
        $db = sys_get_temp_dir() . '/upscale_recon_' . getmypid() . '.sqlite';
        @unlink($db);
        $env = array_merge(getenv(), ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => $db]);
        $proc = proc_open([PHP_BINARY, $root . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($proc);
        self::$pdo = new PDO('sqlite:' . $db);
        self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        self::$pdo->exec("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status) VALUES ('merchant', 'Recon', 'recon-ws', 'a', 'b', 'active')");
        self::$wsId = (int)self::$pdo->lastInsertId();
        self::$pdo->prepare('INSERT INTO billing_accounts (workspace_id, commission_pct, per_sale_fee) VALUES (?, 10, 1)')->execute([self::$wsId]);
        register_shutdown_function(fn() => @unlink($db));
    }

    /** Pedido pago às 15:00 UTC (12:00 em Brasília) do dia dado; $outbox = status na fila ou null (sem linha). */
    private function paidOrder(string $day, float $amount, ?string $outbox, string $orderStatus = 'paid'): int
    {
        $at = $day . ' 15:00:00';
        self::$pdo->prepare("INSERT INTO orders (workspace_id, status, upsell_amount, total_amount, paid_at, created_at) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([self::$wsId, $orderStatus, $amount, $amount, $orderStatus === 'paid' ? $at : null, $at]);
        $id = (int)self::$pdo->lastInsertId();
        self::$pdo->prepare("INSERT INTO transactions (order_id, status, gateway, amount, paid_at, created_at) VALUES (?, 'paid', 'fastsoft', ?, ?, ?)")
            ->execute([$id, $amount, $at, $at]);
        if ($outbox !== null) {
            self::$pdo->prepare('INSERT INTO postback_outbox (workspace_id, order_id, status, next_attempt_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([self::$wsId, $id, $outbox, $at, $at, $at]);
        }
        return $id;
    }

    public function testDailyReportMatchesPaidDeliveredAndCommissionAndFlagsWhatDoesNotClose(): void
    {
        $day = '2026-12-10';
        $ok1 = $this->paidOrder($day, 20.0, 'delivered');
        $ok2 = $this->paidOrder($day, 30.0, 'delivered');
        $gaveUp = $this->paidOrder($day, 10.0, 'gave_up');
        $noRow = $this->paidOrder($day, 40.0, null);
        $open = $this->paidOrder($day, 5.0, null, 'pending'); // Pix pago, pedido em aberto
        $this->paidOrder('2026-12-11', 99.0, 'delivered');    // outro dia: fora

        $r = DailyReconciliation::run(self::$pdo, $day, [self::$wsId]);
        $this->assertEquals(1, count($r));
        $r = $r[0];
        $this->assertEquals(4, $r['paid_count']);
        $this->assertEquals(100.0, $r['paid_amount']);
        $this->assertEquals(2, $r['delivered_count']);
        $this->assertEquals(14.0, $r['commission_estimate'], '10% de 100 + R$ 1 por venda (4 vendas).');
        $tipos = array_column($r['issues'], 'pedidos', 'tipo');
        $this->assertEquals([$gaveUp], $tipos['gave_up'] ?? null);
        $this->assertEquals([$noRow], $tipos['no_row'] ?? null);
        $this->assertEquals([$open], $tipos['tx_paid_order_open'] ?? null);
        $this->assertFalse(isset($tipos['delivered']));
        $this->assertEquals(3, $r['issues_count']);

        // Gravado (uma linha por cliente e dia) e avisado na Central de erros.
        $row = self::$pdo->query("SELECT * FROM reconciliation_reports WHERE day = '$day'")->fetchAll();
        $this->assertEquals(1, count($row));
        $this->assertEquals(3, (int)$row[0]['issues_count']);
        $n = fn() => (int)self::$pdo->query("SELECT COUNT(*) FROM error_events e JOIN error_groups g ON g.id = e.group_id WHERE g.kind = 'reconciliation'")->fetchColumn();
        $this->assertEquals(1, $n());

        // Rodar de novo o mesmo dia atualiza a linha, não duplica.
        self::$pdo->prepare("UPDATE postback_outbox SET status = 'delivered' WHERE order_id = ?")->execute([$gaveUp]);
        $again = DailyReconciliation::run(self::$pdo, $day, [self::$wsId])[0];
        $this->assertEquals(3, $again['delivered_count']);
        $this->assertEquals(1, (int)self::$pdo->query("SELECT COUNT(*) FROM reconciliation_reports WHERE day = '$day'")->fetchColumn());
        $this->assertEquals(2, (int)self::$pdo->query("SELECT issues_count FROM reconciliation_reports WHERE day = '$day'")->fetchColumn());

        // Simulação (--dry-run) não grava nem avisa.
        $before = $n();
        DailyReconciliation::run(self::$pdo, '2026-12-11', [self::$wsId], false);
        $this->assertEquals(0, (int)self::$pdo->query("SELECT COUNT(*) FROM reconciliation_reports WHERE day = '2026-12-11'")->fetchColumn());
        $this->assertEquals($before, $n());
    }
}
