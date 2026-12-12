<?php

namespace Tests\Integration;

use App\Monitor\HealthMonitor;
use PDO;
use Tests\TestCase;

/** Monitor de saúde: confere funil, páginas, vídeo, Pix e entrega das cotas; abre e fecha alertas sozinho. */
class HealthMonitorTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static int $ws = 0;
    private static array $offers = [];

    protected function setUp(): void
    {
        if (self::$pdo) return;
        $root = realpath(__DIR__ . '/../..');
        $db = sys_get_temp_dir() . '/upscale_health_' . getmypid() . '.sqlite';
        @unlink($db);
        $env = array_merge(getenv(), ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => $db]);
        $proc = proc_open([PHP_BINARY, $root . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($proc);
        $p = new PDO('sqlite:' . $db);
        $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $p->exec("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status) VALUES ('merchant', 'Garagem', 'garagem-h', 'a', 'b', 'active')");
        self::$ws = (int)$p->lastInsertId();
        $p->prepare("INSERT INTO campaigns (workspace_id, external_campaign_id, title) VALUES (?, 'c1', 'Ação')")->execute([self::$ws]);
        $camp = (int)$p->lastInsertId();
        foreach ([['up', 'upsell'], ['down', 'downsell']] as [$slug, $role]) {
            $p->prepare("INSERT INTO upsell_offers (workspace_id, campaign_id, title, price, quota_count, slug, offer_role, is_published, is_active) VALUES (?, ?, ?, 90, 294, ?, ?, 1, 1)")
                ->execute([self::$ws, $camp, 'Oferta ' . $slug, 'h-' . $slug, $role]);
            self::$offers[$slug] = (int)$p->lastInsertId();
        }
        $p->prepare('INSERT INTO offer_flows (workspace_id, campaign_id, steps, no_repeat, is_active) VALUES (?, ?, ?, 0, 1)')
            ->execute([self::$ws, $camp, json_encode([['upsell' => self::$offers['up'], 'downsell' => self::$offers['down']]])]);
        self::$pdo = $p;
        register_shutdown_function(fn() => @unlink($db));
    }

    /** Servidor falso: páginas abrem com preço e vídeo; $broken quebra uma URL. */
    private function http(array $broken = []): callable
    {
        return function (string $m, string $url) use ($broken): array {
            foreach ($broken as $b) if (str_contains($url, $b)) return [0, '', 'timeout'];
            if (str_contains($url, '/o/')) {
                $d = ['price' => 90, 'quota_count' => 294, 'theme' => ['anchor_price' => 144, 'vturb_script_url' => 'https://scripts.converteai.net/a/players/b/v4/player.js']];
                return [200, '<script>window.__INITIAL_OFFER_DATA__ = ' . json_encode($d) . ';</script>', ''];
            }
            return [200, 'ok', ''];
        };
    }

    private function byKey(array $r): array { $o = []; foreach ($r as $x) $o[$x['key']] = $x; return $o; }

    public function testChecksFunnelPagesVideoAndPix(): void
    {
        $m = new HealthMonitor(self::$pdo, ['app_key' => 'k'], $this->http());
        $this->assertEquals([self::$ws], $m->activeWorkspaces());
        $r = $this->byKey($m->runWorkspace(self::$ws));
        $f = array_values(array_filter($r, fn($x) => str_starts_with($x['key'], 'funil_')));
        $this->assertEquals('ok', $f[0]['status'] ?? '');
        $up = self::$offers['up'];
        $this->assertEquals('ok', $r["pagina_$up"]['status']);
        $this->assertEquals('ok', $r["video_$up"]['status']);
        $this->assertEquals('fail', $r['pix_gateway']['status'], 'Sem gateway: Pix simulado é falha');
        $st = self::$pdo->query("SELECT COUNT(*) FROM alerts WHERE rule_key = 'saude' AND status = 'aberto'")->fetchColumn();
        $this->assertTrue((int)$st >= 1, 'Falha abre alerta crítico');
        $this->assertTrue((int)self::$pdo->query('SELECT COUNT(*) FROM health_runs')->fetchColumn() >= 1);
    }

    public function testBrokenVideoAndDeliveryProblems(): void
    {
        // Oferta paga sem confirmação da rifa e venda sem callback_url com endereço do painel morto.
        self::$pdo->prepare("INSERT INTO orders (workspace_id, offer_id, status, paid_at, reservation) VALUES (?, ?, 'paid', ?, ?)")
            ->execute([self::$ws, self::$offers['up'], gmdate('Y-m-d H:i:s'), json_encode(['quotas' => 294, 'tickets' => [], 'raffle_notified' => false])]);
        self::$pdo->prepare("INSERT INTO order_access_tokens (token, workspace_id, external_order_id, customer_name, base_amount, is_paid, expires_at, back_url) VALUES ('tk_h1', ?, 'P1', 'Maria', 10, 1, ?, 'https://rifa/p1')")
            ->execute([self::$ws, gmdate('Y-m-d H:i:s', time() + 3600)]);
        self::$pdo->prepare('UPDATE workspaces SET postback_url = ? WHERE id = ?')->execute(['https://abc.ngrok-free.app/x', self::$ws]);
        $m = new HealthMonitor(self::$pdo, ['app_key' => 'k'], $this->http(['converteai']));
        $r = $this->byKey($m->runWorkspace(self::$ws));
        $this->assertEquals('fail', $r['video_' . self::$offers['up']]['status']);
        $this->assertEquals('fail', $r['cotas_entregues']['status']);
        $this->assertEquals('fail', $r['retorno_vendas']['status'], '1 de 1 venda sem retorno (100%)');
        for ($i = 2; $i <= 10; $i++) {
            self::$pdo->prepare("INSERT INTO order_access_tokens (token, workspace_id, external_order_id, customer_name, base_amount, is_paid, expires_at, back_url, callback_url, callback_key) VALUES (?, ?, ?, 'X', 10, 1, ?, 'https://rifa/p', 'https://rifa/cb', 'chave-de-retorno-123456')")
                ->execute(['tk_h' . $i, self::$ws, 'P' . $i, gmdate('Y-m-d H:i:s', time() + 3600)]);
        }
        $r2 = $this->byKey((new HealthMonitor(self::$pdo, ['app_key' => 'k'], $this->http(['converteai'])))->runWorkspace(self::$ws));
        $this->assertEquals('warn', $r2['retorno_vendas']['status'], '1 de 10 (testes avulsos) é só atenção');
        $this->assertEquals('ok', $r['volta_site']['status']);
        // Voltou ao normal: alerta do vídeo resolvido sozinho
        $r = $this->byKey((new HealthMonitor(self::$pdo, ['app_key' => 'k'], $this->http()))->runWorkspace(self::$ws));
        $this->assertEquals('ok', $r['video_' . self::$offers['up']]['status']);
        $st = self::$pdo->prepare("SELECT status FROM alerts WHERE dedupe_key = ? ORDER BY id DESC LIMIT 1");
        $st->execute(['saude:' . self::$ws . ':video_' . self::$offers['up']]);
        $this->assertEquals('resolvido', $st->fetchColumn());
    }

    public function testUnpublishedOfferMakesFunnelFail(): void
    {
        self::$pdo->prepare('UPDATE upsell_offers SET is_published = 0 WHERE id = ?')->execute([self::$offers['down']]);
        $r = (new HealthMonitor(self::$pdo, ['app_key' => 'k'], $this->http()))->runWorkspace(self::$ws);
        $funnel = array_values(array_filter($r, fn($x) => str_starts_with($x['key'], 'funil_')))[0];
        $this->assertEquals('fail', $funnel['status']);
        self::$pdo->prepare('UPDATE upsell_offers SET is_published = 1 WHERE id = ?')->execute([self::$offers['down']]);
    }
}
