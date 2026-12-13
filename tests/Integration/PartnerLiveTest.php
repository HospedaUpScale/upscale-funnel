<?php

namespace Tests\Integration;

use App\Billing\Billing;
use App\Partners\Ledger;
use App\Partners\Partners;
use PDO;
use Tests\TestCase;

/** Painel do parceiro ao vivo: a parte de hoje cresce com cada venda paga, antes do fechamento. */
class PartnerLiveTest extends TestCase
{
    public function testLiveShareGrowsWithTodaySales(): void
    {
        $root = realpath(__DIR__ . '/../..');
        $db = sys_get_temp_dir() . '/upscale_plive_' . getmypid() . '.sqlite';
        @unlink($db);
        $env = array_merge(getenv(), ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => $db]);
        $proc = proc_open([PHP_BINARY, $root . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($proc);
        $p = new PDO('sqlite:' . $db);
        $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $p->exec("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status) VALUES ('merchant', 'Garagem', 'g-live', 'a', 'b', 'active')");
        $ws = (int)$p->lastInsertId();
        Billing::saveAccount($p, $ws, ['commission_pct' => 25, 'billing_cycle' => 'daily', 'collection_method' => 'split', 'sales_base' => 'pages']);
        $partner = Partners::create($p, ['name' => 'Sorteamos', 'pct' => 15, 'base' => 'agency_revenue']);
        $pid = (int)($partner['id'] ?? $partner['partner_id']);
        Partners::link($p, $pid, $ws, 100, Ledger::today());

        $this->assertEquals(0.0, Partners::live($p, $pid)['today']);
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->setTime(12, 0)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $p->prepare("INSERT INTO orders (workspace_id, status, upsell_amount, total_amount, paid_at, created_at) VALUES (?, 'paid', 90, 90, ?, ?)")->execute([$ws, $now, $now]);
        $l = Partners::live($p, $pid);
        $this->assertEquals(3.38, $l['today'], '90 × 25% × 15%');
        $this->assertEquals(1, $l['clients'][0]['today_sales']);
        $p->prepare("INSERT INTO orders (workspace_id, status, upsell_amount, total_amount, paid_at, created_at) VALUES (?, 'paid', 29.9, 29.9, ?, ?)")->execute([$ws, $now, $now]);
        $this->assertEquals(4.5, Partners::live($p, $pid)['today'], 'cresce com a nova venda');
        @unlink($db);
    }
}
