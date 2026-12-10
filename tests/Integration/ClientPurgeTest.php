<?php

namespace Tests\Integration;

use App\Maintenance\ClientPurge;
use PDO;
use Tests\TestCase;

/** Limpeza de clientes: só mexe no cliente pedido, mantém o cadastro no "zerar" e apaga tudo no "excluir". */
class ClientPurgeTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $root = realpath(__DIR__ . '/../..');
        $db = sys_get_temp_dir() . '/upscale_purge_' . getmypid() . '_' . bin2hex(random_bytes(3)) . '.sqlite';
        $env = array_merge(getenv(), ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => $db]);
        $proc = proc_open([PHP_BINARY, $root . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($proc);
        $this->pdo = new PDO('sqlite:' . $db);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        register_shutdown_function(fn() => @unlink($db));
    }

    private function client(string $slug): int
    {
        $p = $this->pdo;
        $p->prepare("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status) VALUES ('merchant', ?, ?, ?, ?, 'active')")
            ->execute([$slug, $slug, hash('sha256', $slug . 'a'), hash('sha256', $slug . 'b')]);
        $ws = (int)$p->lastInsertId();
        $p->prepare("INSERT INTO campaigns (workspace_id, title) VALUES (?, 'Camp')")->execute([$ws]);
        $camp = (int)$p->lastInsertId();
        $p->prepare("INSERT INTO upsell_offers (workspace_id, campaign_id, title, price, quota_count, slug) VALUES (?, ?, 'Oferta', 10, 5, ?)")->execute([$ws, $camp, $slug . '-o']);
        $offer = (int)$p->lastInsertId();
        $p->prepare("INSERT INTO customers (workspace_id, name, phone) VALUES (?, 'Maria', '62999990000')")->execute([$ws]);
        $cust = (int)$p->lastInsertId();
        $p->prepare("INSERT INTO orders (workspace_id, customer_id, offer_id, status, external_order_id, total_amount) VALUES (?, ?, ?, 'paid', ?, 10)")->execute([$ws, $cust, $offer, $slug . '-1']);
        $order = (int)$p->lastInsertId();
        $p->prepare("INSERT INTO transactions (order_id, status, gateway, amount) VALUES (?, 'paid', 'mock', 10)")->execute([$order]);
        $p->prepare("INSERT INTO conversion_events (workspace_id, order_id, event_name) VALUES (?, ?, 'pix_paid')")->execute([$ws, $order]);
        $p->prepare("INSERT INTO client_notes (workspace_id, body, created_at) VALUES (?, 'nota', CURRENT_TIMESTAMP)")->execute([$ws]);
        return $ws;
    }

    private function count(string $table, string $where = '1=1', array $p = []): int
    {
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM $table WHERE $where");
        $st->execute($p);
        return (int)$st->fetchColumn();
    }

    public function testResetKeepsSetupAndOnlyTouchesThatClient(): void
    {
        $a = $this->client('cli-a');
        $b = $this->client('cli-b');
        $purge = new ClientPurge($this->pdo);
        $prev = $purge->preview($a);
        $this->assertEquals(1, $prev['orders'] ?? 0);
        $this->assertEquals(1, $prev['transactions'] ?? 0);

        $purge->resetData($a);
        foreach (['orders', 'customers', 'conversion_events', 'client_notes'] as $t) {
            $this->assertEquals(0, $this->count($t, 'workspace_id = ?', [$a]), "$t do cliente A zerado");
            $this->assertEquals(1, $this->count($t, 'workspace_id = ?', [$b]), "$t do cliente B intacto");
        }
        $this->assertEquals(1, $this->count('transactions'), 'Só a transação do B sobra.');
        $this->assertEquals(1, $this->count('workspaces', 'id = ?', [$a]), 'Cadastro mantido.');
        $this->assertEquals(1, $this->count('upsell_offers', 'workspace_id = ?', [$a]), 'Oferta mantida.');
        $this->assertEquals(1, $this->count('campaigns', 'workspace_id = ?', [$a]), 'Campanha mantida.');
    }

    public function testDeleteRemovesEverythingOfThatClientOnly(): void
    {
        $a = $this->client('cli-a');
        $b = $this->client('cli-b');
        (new ClientPurge($this->pdo))->deleteClient($a);
        $this->assertEquals(0, $this->count('workspaces', 'id = ?', [$a]));
        foreach (['upsell_offers', 'campaigns', 'orders', 'customers'] as $t) {
            $this->assertEquals(0, $this->count($t, 'workspace_id = ?', [$a]), "$t do A apagado");
            $this->assertEquals(1, $this->count($t, 'workspace_id = ?', [$b]), "$t do B intacto");
        }
    }

    public function testRemoveUsersKeepsOnlyTheListed(): void
    {
        $ids = [];
        foreach (['master@x.com', 'outro@x.com', 'mais@x.com'] as $e) {
            $this->pdo->prepare("INSERT INTO users (name, email, password_hash) VALUES ('U', ?, 'h')")->execute([$e]);
            $ids[] = (int)$this->pdo->lastInsertId();
        }
        (new ClientPurge($this->pdo))->removeUsersExcept([$ids[0]]);
        $this->assertEquals(1, $this->count('users'));
        $this->assertEquals(1, $this->count('users', 'id = ?', [$ids[0]]));
    }
}
