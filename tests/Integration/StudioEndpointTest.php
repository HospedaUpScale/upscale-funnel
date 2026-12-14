<?php

namespace Tests\Integration;

use App\Database\Connection;
use PDO;
use Tests\TestCase;

/**
 * Frente 7 — Estúdio de páginas: endpoint api/admin/v2/estudio.php.
 * Cada chamada roda num processo PHP separado (o endpoint encerra com exit), com um token de super admin de teste.
 */
class StudioEndpointTest extends TestCase
{
    private PDO $pdo;
    private string $token;
    private int $offerId = 0;
    private int $otherWs = 0;
    private string $merchantToken = '';

    protected function setUp(): void
    {
        $this->pdo = Connection::make();
        // Garante as tabelas da migration 0049 no banco local (os dois CREATE são IF NOT EXISTS).
        $this->pdo->exec((string)file_get_contents(dirname(__DIR__, 2) . '/migrations/0049_studio_device_checks.sqlite.sql'));
        $this->token = 'studio-test-' . bin2hex(random_bytes(8));
        $theme = ['layout' => 'vsl', 'lx_booster_title' => '', 'lx_booster_chance' => 'Você tem {numeros}x mais chance', 'video_src' => '/uploads/demo.mp4'];
        $st = $this->pdo->prepare("INSERT INTO upsell_offers (workspace_id, title, subtitle, price, quota_count, slug, is_published, theme_config, draft_config, is_active, offer_role)
            VALUES (1, 'Booster Ouro Premium 200X', 'Teste estúdio', 90, 200, ?, 0, ?, ?, 1, 'upsell')");
        $st->execute(['estudio-test-' . bin2hex(random_bytes(4)), json_encode($theme), json_encode(['title' => 'Booster Ouro Premium 200X', 'theme' => $theme])]);
        $this->offerId = (int)$this->pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM device_checks WHERE offer_id = ?')->execute([$this->offerId]);
        $this->pdo->prepare('DELETE FROM studio_preview_links WHERE offer_id = ?')->execute([$this->offerId]);
        $this->pdo->prepare('DELETE FROM upsell_offers WHERE id = ?')->execute([$this->offerId]);
        if ($this->otherWs) $this->pdo->prepare('DELETE FROM workspaces WHERE id = ?')->execute([$this->otherWs]);
    }

    /** Roda o endpoint e devolve [status HTTP, corpo]. */
    private function call(string $method, array $get, array $post = [], ?string $token = null): array
    {
        $script = '<?php
$_SERVER["REQUEST_METHOD"] = ' . var_export($method, true) . ';
$_SERVER["REQUEST_URI"] = "/api/admin/v2/estudio.php";
$_SERVER["HTTP_HOST"] = "127.0.0.1";
$_GET = ' . var_export($get, true) . ';
$_POST = ' . var_export($post, true) . ';
' . ($token !== null ? '$_SERVER["HTTP_AUTHORIZATION"] = ' . var_export('Bearer ' . $token, true) . ';' : '') . '
register_shutdown_function(function () { fwrite(STDERR, "HTTP_CODE=" . (int)http_response_code()); });
require ' . var_export(dirname(__DIR__, 2) . '/api/admin/v2/estudio.php', true) . ';';
        $file = tempnam(sys_get_temp_dir(), 'estudio');
        file_put_contents($file, $script);
        $env = array_merge(getenv(), ['SUPER_ADMIN_TOKEN' => $this->token, 'APP_ENV' => 'production']);
        $proc = proc_open([PHP_BINARY, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]); proc_close($proc);
        @unlink($file);
        preg_match('/HTTP_CODE=(\d+)/', (string)$err, $m);
        return [(int)($m[1] ?? 0), (string)$out];
    }

    private function json(string $method, array $get, array $post = [], ?string $token = null): array
    {
        [$code, $out] = $this->call($method, $get, $post, $token ?? $this->token);
        $data = json_decode($out, true);
        $this->assertTrue(is_array($data), 'Resposta deve ser JSON: ' . substr($out, 0, 200));
        return [$code, $data];
    }

    public function testRequiresLogin(): void
    {
        [$code] = $this->call('GET', ['action' => 'list', 'workspace_id' => 1]);
        $this->assertEquals(401, $code);
    }

    public function testListAndLoad(): void
    {
        [$code, $d] = $this->json('GET', ['action' => 'list', 'workspace_id' => 1]);
        $this->assertEquals(200, $code);
        $this->assertEquals(6, count($d['devices']));
        $ids = array_column($d['offers'], 'id');
        $this->assertTrue(in_array($this->offerId, $ids, true), 'A oferta de teste aparece na lista.');
        [$code, $d] = $this->json('GET', ['action' => 'load', 'workspace_id' => 1, 'offer_id' => $this->offerId]);
        $this->assertEquals(200, $code);
        $this->assertEquals('vsl', $d['offer']['theme']['layout']);
        $this->assertTrue(in_array('lx_booster_title', $d['keys'], true));
        [$code] = $this->json('GET', ['action' => 'load', 'workspace_id' => 1, 'offer_id' => 99999999]);
        $this->assertEquals(404, $code);
    }

    public function testSaveChecksValidatesAndStoresWorstStatus(): void
    {
        [$code] = $this->json('POST', ['action' => 'save_checks'], ['workspace_id' => 1, 'offer_id' => $this->offerId,
            'results' => [['device' => 'nokia-3310', 'status' => 'ok']]]);
        $this->assertEquals(422, $code);

        [$code, $d] = $this->json('POST', ['action' => 'save_checks'], ['workspace_id' => 1, 'offer_id' => $this->offerId, 'results' => [
            ['device' => 'iphone-se', 'status' => 'ok', 'reasons' => [['code' => 'cta_below', 'level' => 'bad', 'text' => 'iPhone SE: o botão fica 57 px abaixo da tela', 'px' => 57]]],
            ['device' => 'iphone-15', 'status' => 'ok', 'reasons' => []],
        ]]);
        $this->assertEquals(200, $code);
        $this->assertEquals('bad', $d['check']['status'], 'A situação nunca é melhor que o pior motivo.');

        [$code, $d] = $this->json('GET', ['action' => 'checks', 'workspace_id' => 1, 'offer_id' => $this->offerId]);
        $this->assertEquals(200, $code);
        $this->assertEquals(2, count($d['latest']['devices']));
        $this->assertTrue($d['current'], 'A checagem é da versão atual do rascunho.');
        $this->assertEquals(57, $d['latest']['devices'][0]['reasons'][0]['px']);
        $this->assertEquals(551, $d['latest']['devices'][0]['height'], 'Altura medida = tela menos barras do navegador.');

        [, $d] = $this->json('GET', ['action' => 'list', 'workspace_id' => 1]);
        $row = array_values(array_filter($d['offers'], fn($o) => $o['id'] === $this->offerId))[0];
        $this->assertEquals('bad', $row['check']['status']);
        $this->assertEquals(1, $row['check']['bad']);
    }

    public function testDraftOnlyTouchesStudioKeysAndPublishCopiesDraft(): void
    {
        [$code, $d] = $this->json('POST', ['action' => 'save_draft'], ['workspace_id' => 1, 'offer_id' => $this->offerId,
            'theme' => ['lx_booster_title' => 'Booster 200X', 'lx_cta_at' => 9999, 'video_src' => '/evil.mp4', 'cta_label' => 'Ativar por {preco}']]);
        $this->assertEquals(200, $code);
        $row = $this->pdo->query('SELECT * FROM upsell_offers WHERE id = ' . $this->offerId)->fetch(PDO::FETCH_ASSOC);
        $draft = json_decode($row['draft_config'], true);
        $this->assertEquals('Booster 200X', $draft['theme']['lx_booster_title']);
        $this->assertEquals('/uploads/demo.mp4', $draft['theme']['video_src'], 'Vídeo não é editável pelo Estúdio.');
        $this->assertEquals(600.0, (float)$draft['theme']['lx_cta_at'], 'Tempo limitado pelo OfferTheme.');
        $this->assertEquals(0, (int)$row['is_published']);
        $this->assertEquals(90.0, (float)$row['price']);

        // Sem checkout (gateway real ou Pix de teste) a oferta não publica (regra do Lucas).
        $ws = $this->pdo->query('SELECT gateway_provider, gateway_credentials, pix_test_until FROM workspaces WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        try {
            $this->pdo->exec("UPDATE workspaces SET gateway_provider = 'mock', gateway_credentials = NULL, pix_test_until = NULL WHERE id = 1");
            [$code, $d] = $this->json('POST', ['action' => 'publish'], ['workspace_id' => 1, 'offer_id' => $this->offerId, 'theme' => []]);
            $this->assertEquals(409, $code);
            $this->assertEquals('checkout_missing', $d['code'] ?? null);
            $this->pdo->exec("UPDATE workspaces SET pix_test_until = '2099-01-01 00:00:00' WHERE id = 1");
            [$code, $d] = $this->json('POST', ['action' => 'publish'], ['workspace_id' => 1, 'offer_id' => $this->offerId, 'theme' => []]);
        } finally {
            $this->pdo->prepare('UPDATE workspaces SET gateway_provider = ?, gateway_credentials = ?, pix_test_until = ? WHERE id = 1')
                ->execute([$ws['gateway_provider'], $ws['gateway_credentials'], $ws['pix_test_until']]);
        }
        $this->assertEquals(200, $code);
        $row = $this->pdo->query('SELECT * FROM upsell_offers WHERE id = ' . $this->offerId)->fetch(PDO::FETCH_ASSOC);
        $this->assertEquals(1, (int)$row['is_published']);
        $this->assertEquals('Booster 200X', json_decode($row['published_config'], true)['theme']['lx_booster_title']);
    }

    public function testOptimizeSuggestsDeterministicRules(): void
    {
        [$code, $d] = $this->json('POST', ['action' => 'optimize'], ['workspace_id' => 1, 'offer_id' => $this->offerId,
            'theme' => ['lx_booster_title' => '', 'lx_booster_chance' => 'Você tem {numeros}x mais chance', 'lx_video_pos' => 50],
            'results' => [['device' => 'iphone-se', 'metrics' => ['cta_hidden_px' => 57, 'title_lines' => 2, 'card_video_overlap' => 0.4]]]]);
        $this->assertEquals(200, $code);
        $ids = array_column($d['suggestions'], 'id');
        $this->assertTrue(in_array('title', $ids, true));
        $this->assertTrue(in_array('hide_chance', $ids, true));
        $this->assertTrue(in_array('video_up', $ids, true));
        $title = array_values(array_filter($d['suggestions'], fn($s) => $s['id'] === 'title'))[0];
        $this->assertEquals('Booster 200X', $title['changes'][0]['after']);
        $this->assertEquals(57, $d['summary']['hidden_px']);
    }

    public function testPreviewLinkRendersDraftWithoutPixOrTracking(): void
    {
        [$code, $d] = $this->json('POST', ['action' => 'preview_link'], ['workspace_id' => 1, 'offer_id' => $this->offerId]);
        $this->assertEquals(200, $code);
        parse_str((string)parse_url($d['url'], PHP_URL_QUERY), $qs);
        [$code, $html] = $this->call('GET', ['action' => 'page', 't' => $qs['t']]);
        $this->assertEquals(200, $code);
        $this->assertStringContains('window.__INITIAL_OFFER_DATA__', $html);
        $this->assertStringContains('"modelo":true', $html);
        $this->assertStringContains('"id":0', $html);
        [$code] = $this->call('GET', ['action' => 'page', 't' => 'token-que-nao-existe-123']);
        $this->assertEquals(404, $code);
    }

    public function testMerchantCannotSeeAnotherWorkspace(): void
    {
        $this->merchantToken = 'studio-merchant-' . bin2hex(random_bytes(8));
        $this->pdo->prepare("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status) VALUES ('merchant', 'Cliente teste estúdio', ?, ?, ?, 'active')")
            ->execute(['estudio-ws-' . bin2hex(random_bytes(4)), hash('sha256', 'api-' . $this->merchantToken), hash('sha256', $this->merchantToken)]);
        $this->otherWs = (int)$this->pdo->lastInsertId();
        [$code] = $this->json('GET', ['action' => 'list', 'workspace_id' => 1], [], $this->merchantToken);
        $this->assertEquals(403, $code);
        [$code] = $this->json('POST', ['action' => 'save_draft'], ['workspace_id' => 1, 'offer_id' => $this->offerId, 'theme' => ['lx_booster_title' => 'x']], $this->merchantToken);
        $this->assertEquals(403, $code);
        [$code, $d] = $this->json('GET', ['action' => 'list', 'workspace_id' => $this->otherWs], [], $this->merchantToken);
        $this->assertEquals(200, $code);
        $this->assertEquals([], $d['offers']);
    }
}
