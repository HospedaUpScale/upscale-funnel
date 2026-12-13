<?php

namespace Tests\Integration;

use App\Billing\Billing;
use App\Partners\Partners;
use PDO;
use Tests\TestCase;

/** Cliente que paga por split: o fechamento sai sozinho já pago e lança a parte do parceiro. */
class SplitSettlementTest extends TestCase
{
    public function testSplitClosesPaidAndFeedsPartner(): void
    {
        $root = realpath(__DIR__ . '/../..');
        $db = sys_get_temp_dir() . '/upscale_split_' . getmypid() . '.sqlite';
        @unlink($db);
        $env = array_merge(getenv(), ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => $db]);
        $proc = proc_open([PHP_BINARY, $root . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($proc);
        $p = new PDO('sqlite:' . $db);
        $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $p->exec("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status) VALUES ('merchant', 'Garagem', 'g-split', 'a', 'b', 'active')");
        $ws = (int)$p->lastInsertId();
        $tz = new \DateTimeZone('America/Sao_Paulo');
        $today = new \DateTimeImmutable('2026-12-13 10:00', $tz);
        // Duas vendas de oferta em 12/12 (R$ 90 + R$ 29,90)
        foreach ([90, 29.9] as $v) {
            $p->prepare("INSERT INTO orders (workspace_id, status, upsell_amount, total_amount, paid_at, created_at) VALUES (?, 'paid', ?, ?, '2026-12-12 15:00:00', '2026-12-12 15:00:00')")->execute([$ws, $v, $v]);
        }
        Billing::saveAccount($p, $ws, ['commission_pct' => 25, 'billing_cycle' => 'daily', 'collection_method' => 'split', 'sales_base' => 'pages']);
        $partner = Partners::create($p, ['name' => 'Sorteamos', 'pct' => 15, 'base' => 'agency_revenue']);
        $pid = (int)($partner['id'] ?? $partner['partner_id']);
        Partners::link($p, $pid, $ws, 100, '2026-12-12');

        // Geração manual do ciclo não cobra cliente com split
        $prev = array_values(array_filter(Billing::cyclePreview($p, $today), fn($r) => $r['workspace_id'] === $ws));
        $this->assertEquals('skip', $prev[0]['action']);

        $r = Billing::settleSplit($p, $today);
        $this->assertEquals(1, count($r['created']));
        $this->assertEquals(1, count($r['paid']));
        $inv = Billing::invoice($p, $r['paid'][0]);
        $this->assertEquals('paid', $inv['status']);
        $this->assertEquals(29.98, round((float)$inv['amount'], 2), '25% de R$ 119,90');
        $led = $p->query("SELECT status, amount FROM partner_ledger WHERE partner_id = $pid")->fetchAll();
        $this->assertEquals(1, count($led));
        $this->assertEquals('disponivel', $led[0]['status']);
        $this->assertEquals(4.5, round((float)$led[0]['amount'], 2), '15% de R$ 29,98');

        // Rodar de novo não duplica
        $again = Billing::settleSplit($p, $today);
        $this->assertEquals(0, count($again['created']) + count($again['paid']));
        @unlink($db);
    }
}
