<?php

namespace Tests\Integration;

use App\Database\Migrator;
use App\Repositories\OrderRepository;
use App\Repositories\TransactionRepository;
use App\Support\PaymentSettlement;
use App\Support\RafflePostback;
use PDO;
use Tests\TestCase;

/**
 * Segundo destino do aviso de cotas pagas (painel Bring Marketing).
 *
 * Sobe dois servidores embutidos: o upScale (APP_ENV=local, para aceitar destino http em 127.0.0.1)
 * e um "receptor" que grava cada POST recebido (caminho, cabeçalhos e corpo cru) num arquivo.
 * O servidor embutido atende uma requisição por vez: a resposta de qualquer chamada seguinte prova
 * que o register_shutdown_function da anterior (onde sai o envio ao Bring) já terminou.
 */
class BringPostbackTest extends TestCase
{
    private const POSTBACK_SECRET = 'segredo-global-da-rifa-teste';
    private const BRING_SECRET = 'chave-do-bring-por-workspace-123';

    private static ?array $procs = null;
    private static string $base = '';
    private static string $receiver = '';
    private static string $receiverLog = '';
    private static string $dbPath = '';
    private static string $tmpDir = '';
    private static ?PDO $pdo = null;
    private static array $ws = [];

    protected function setUp(): void
    {
        if (self::$procs !== null) return;
        $root = realpath(__DIR__ . '/../..');
        self::$tmpDir = sys_get_temp_dir() . '/upscale_bring_' . getmypid() . '_' . bin2hex(random_bytes(3));
        @mkdir(self::$tmpDir, 0700, true);
        self::$dbPath = self::$tmpDir . '/db.sqlite';
        self::$receiverLog = self::$tmpDir . '/received.jsonl';
        touch(self::$receiverLog);

        $env = array_merge(getenv(), [
            'APP_ENV'           => 'local',
            'ANTHROPIC_API_KEY' => '',
            'DB_DRIVER'         => 'sqlite',
            'DB_SQLITE_PATH'    => self::$dbPath,
            'POSTBACK_SECRET'   => self::POSTBACK_SECRET,
            'SUPER_ADMIN_TOKEN' => 'super-token-bring-teste',
            'LOG_DIR'           => self::$tmpDir . '/logs',
        ]);
        $proc = proc_open([PHP_BINARY, $root . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($proc);

        self::$pdo = new PDO('sqlite:' . self::$dbPath);
        self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        foreach (['bring-a', 'bring-b'] as $slug) {
            $apiToken = 'api_' . $slug . '_' . bin2hex(random_bytes(6));
            self::$pdo->prepare("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status) VALUES ('merchant', ?, ?, ?, ?, 'active')")
                ->execute([$slug, $slug, hash('sha256', $apiToken), hash('sha256', 'adm_' . $apiToken)]);
            self::$ws[$slug] = ['id' => (int)self::$pdo->lastInsertId(), 'api_token' => $apiToken];
        }

        // Receptor: grava cada POST e responde como a rifa (/rifa) ou como o Bring (/bring → 201).
        file_put_contents(self::$tmpDir . '/receiver.php', <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$h = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);
file_put_contents(getenv('RECEIVER_LOG'), json_encode(['path' => $path, 'headers' => $h, 'body' => file_get_contents('php://input')]) . "\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');
if (str_starts_with($path, '/bring')) { http_response_code(201); echo '{"ok":true}'; return; }
echo '{"status":"ok","tickets":[]}';
PHP);
        $rPort = self::freePort();
        $aPort = self::freePort();
        self::$receiver = "http://127.0.0.1:{$rPort}";
        self::$base = "http://127.0.0.1:{$aPort}";
        self::$procs = [
            proc_open([PHP_BINARY, '-S', "127.0.0.1:{$rPort}", self::$tmpDir . '/receiver.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p1, self::$tmpDir, ['RECEIVER_LOG' => self::$receiverLog] + getenv()),
            proc_open([PHP_BINARY, '-S', "127.0.0.1:{$aPort}", $root . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p2, $root, $env),
        ];
        self::waitFor($rPort);
        self::waitFor($aPort);

        // Destino da rifa (retorno do workspace) no receptor.
        self::$pdo->prepare('UPDATE workspaces SET postback_url = ? WHERE id = ?')->execute([self::$receiver . '/rifa', self::$ws['bring-a']['id']]);

        register_shutdown_function(static function () {
            foreach (self::$procs ?? [] as $p) @proc_terminate($p);
            foreach (glob(self::$tmpDir . '/{,logs/}*', GLOB_BRACE) ?: [] as $f) if (is_file($f)) @unlink($f);
            @rmdir(self::$tmpDir . '/logs');
            @rmdir(self::$tmpDir);
        });
    }

    private static function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        return $port;
    }

    private static function waitFor(int $port): void
    {
        for ($i = 0; $i < 50; $i++) {
            $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($c) { fclose($c); return; }
            usleep(100000);
        }
    }

    private function http(string $method, string $path, ?array $json = null, array $headers = []): array
    {
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", array_merge(['Content-Type: application/json', 'Host: 127.0.0.1'], $headers)),
            'content' => $json !== null ? json_encode($json) : '', 'ignore_errors' => true, 'timeout' => 30,
        ]]);
        $body = @file_get_contents(self::$base . $path, false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int)$m[1];
        }
        return [$status, json_decode((string)$body, true), (string)$body];
    }

    private function admin(string $slug): array
    {
        return ['Authorization: Bearer adm_' . self::$ws[$slug]['api_token']];
    }

    private function hook(string $slug = 'bring-a'): string
    {
        return '/api/admin/webhook-info.php?workspace_id=' . self::$ws[$slug]['id'];
    }

    /** Salva URL https + chave pelo painel (a chave fica cifrada com a chave do servidor) e aponta a URL para o receptor. */
    private function configureBring(string $url, bool $enabled = true): void
    {
        [$st] = $this->http('POST', $this->hook(), ['action' => 'save_bring_postback', 'bring_postback_url' => 'https://bring.exemplo.com/webhooks/providers/upscale/7',
            'bring_postback_secret' => self::BRING_SECRET, 'bring_postback_enabled' => $enabled], $this->admin('bring-a'));
        $this->assertEquals(200, $st);
        self::$pdo->prepare('UPDATE workspaces SET bring_postback_url = ? WHERE id = ?')->execute([$url, self::$ws['bring-a']['id']]);
    }

    private function pendingOrder(): array
    {
        $order = (new OrderRepository(self::$pdo))->create([
            'workspace_id' => self::$ws['bring-a']['id'], 'status' => 'pending',
            'external_order_id' => 'rifa_' . bin2hex(random_bytes(4)), 'total_amount' => 47.5, 'upsell_amount' => 47.5,
        ]);
        $tx = (new TransactionRepository(self::$pdo))->create([
            'order_id' => $order['id'], 'type' => 'upsell_order', 'status' => 'pending', 'gateway' => 'mock',
            'gateway_tx_id' => 'mock_tx_' . bin2hex(random_bytes(6)), 'amount' => 47.5, 'expires_at' => date('Y-m-d H:i:s', time() + 900),
        ]);
        return ['order' => $order, 'tx' => $tx];
    }

    private function payByGateway(array $p): array
    {
        $r = $this->http('POST', '/api/webhook.php?token=' . urlencode(self::$ws['bring-a']['api_token']), ['txid' => $p['tx']['gateway_tx_id'], 'status' => 'paid']);
        $this->http('GET', $this->hook(), null, $this->admin('bring-a')); // espera o fim do shutdown da anterior
        return $r;
    }

    /** POSTs recebidos para este pedido, por caminho. */
    private function received(int $orderId): array
    {
        $out = [];
        foreach (file(self::$receiverLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $r = json_decode($line, true);
            $b = json_decode((string)$r['body'], true);
            if (($b['order_id'] ?? null) === $orderId) $out[] = $r;
        }
        return $out;
    }

    private function events(int $orderId, string $name): array
    {
        $st = self::$pdo->prepare('SELECT metadata FROM conversion_events WHERE order_id = ? AND event_name = ?');
        $st->execute([$orderId, $name]);
        return array_map(fn($m) => json_decode((string)$m, true), $st->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testPaidPixGoesToRaffleAndBringWithTheSameBody(): void
    {
        $this->configureBring(self::$receiver . '/bring/upscale/7');
        $p = $this->pendingOrder();
        [$st, $data] = $this->payByGateway($p);
        $this->assertEquals(200, $st);
        $this->assertEquals('success', $data['status']);
        $this->assertTrue($data['postback_delivery']['delivered'], 'Rifa avisada como antes.');

        $got = $this->received((int)$p['order']['id']);
        $this->assertEquals(['/rifa', '/bring/upscale/7'], array_column($got, 'path'), 'Dois POSTs: rifa primeiro, Bring depois.');
        [$rifa, $bring] = $got;
        $rifaBody = json_decode($rifa['body'], true);
        $bringBody = json_decode($bring['body'], true);
        $this->assertTrue(isset($rifaBody['signature']), 'A rifa continua recebendo o campo legado.');
        $this->assertFalse(array_key_exists('signature', $bringBody), 'O Bring não recebe o campo legado.');
        unset($rifaBody['signature']);
        $this->assertEquals($rifaBody, $bringBody, 'Mesmo corpo (mesmo order_id, valor e paid_at).');
        $this->assertEquals('upsell.quotas_paid', $bringBody['event']);
        $this->assertEquals(47.5, $bringBody['amount_paid']);
        $this->assertEquals('sha256=' . hash_hmac('sha256', $bring['body'], self::BRING_SECRET), $bring['headers']['x-upscale-signature']);
        $this->assertEquals('sha256=' . hash_hmac('sha256', $rifa['body'], self::POSTBACK_SECRET), $rifa['headers']['x-upscale-signature'], 'Rifa segue com o segredo global.');
        $this->assertFalse(isset($bring['headers']['authorization']), 'Sem Authorization para o Bring.');
        $this->assertEquals('upsell.quotas_paid', $bring['headers']['x-upscale-event']);

        $ev = $this->events((int)$p['order']['id'], 'postback_bring');
        $this->assertEquals(1, count($ev));
        $this->assertEquals('127.0.0.1', $ev[0]['url'], 'Só o host vai para o registro.');
        $this->assertTrue($ev[0]['result']['delivered']);
        $this->assertEquals(201, $ev[0]['result']['status_code']);
        $this->assertFalse(array_key_exists('body', $ev[0]['result']));
        $this->assertEquals(1, count($this->events((int)$p['order']['id'], 'postback')), 'Evento da rifa inalterado.');
    }

    public function testBringDownDoesNotChangeTheSettlement(): void
    {
        $this->configureBring('http://127.0.0.1:' . self::freePort() . '/bring'); // ninguém escuta
        $p = $this->pendingOrder();
        [$st, $data] = $this->payByGateway($p);
        $this->assertEquals(200, $st);
        $this->assertEquals('success', $data['status']);
        $this->assertTrue($data['postback_delivery']['delivered']);
        $this->assertEquals(['delivered', 'attempts', 'status_code', 'response'], array_keys($data['postback_delivery']), 'Resposta igual à de sempre.');
        $tx = self::$pdo->prepare('SELECT status FROM transactions WHERE id = ?');
        $tx->execute([$p['tx']['id']]);
        $txStatus = $tx->fetchColumn();
        $tx->closeCursor(); // SQLite: cursor aberto segura o banco para o servidor
        $this->assertEquals('paid', $txStatus);
        $this->assertEquals(['/rifa'], array_column($this->received((int)$p['order']['id']), 'path'));
        $ev = $this->events((int)$p['order']['id'], 'postback_bring');
        $this->assertEquals(1, count($ev));
        $this->assertFalse($ev[0]['result']['delivered']);
        $this->assertEquals(3, $ev[0]['result']['attempts'], 'Fora do ar: 3 tentativas, como a rifa.');
    }

    public function testSimulatedPixNeverGoesToBring(): void
    {
        $this->configureBring(self::$receiver . '/bring/upscale/7');
        $p = $this->pendingOrder();
        [$st, $data] = $this->http('POST', '/api/admin/force-payment.php', ['order_id' => $p['order']['id']], $this->admin('bring-a'));
        $this->assertEquals(200, $st);
        $this->assertTrue($data['postback_delivery']['delivered']);
        $this->http('GET', $this->hook(), null, $this->admin('bring-a'));
        $this->assertEquals(['/rifa'], array_column($this->received((int)$p['order']['id']), 'path'), 'Pix de teste só avisa a rifa.');
        $this->assertEquals([], $this->events((int)$p['order']['id'], 'postback_bring'));
    }

    public function testDisabledBringSendsNothing(): void
    {
        $this->configureBring(self::$receiver . '/bring/upscale/7', false);
        $p = $this->pendingOrder();
        $this->payByGateway($p);
        $this->assertEquals(['/rifa'], array_column($this->received((int)$p['order']['id']), 'path'));
        $this->assertEquals(null, RafflePostback::bringTarget(self::$pdo, self::$ws['bring-a']['id']));
    }

    public function testAdminSavesBringButNeverReturnsTheKey(): void
    {
        $hook = $this->hook();
        $adm = $this->admin('bring-a');
        // Endereço interno (localhost, IP privado) é recusado fora de APP_ENV=local: ver SecurityHardeningTest.
        foreach (['http://bring.exemplo.com/w', 'nao-e-url', 'https://user:pw@bring.exemplo.com/w'] as $bad) {
            [$st] = $this->http('POST', $hook, ['action' => 'save_bring_postback', 'bring_postback_url' => $bad, 'bring_postback_secret' => self::BRING_SECRET], $adm);
            $this->assertEquals(422, $st, $bad);
        }
        [$short] = $this->http('POST', $hook, ['action' => 'save_bring_postback', 'bring_postback_url' => 'https://bring.exemplo.com/w', 'bring_postback_secret' => 'curta'], $adm);
        $this->assertEquals(422, $short, 'Chave com menos de 16 caracteres.');
        [$long] = $this->http('POST', $hook, ['action' => 'save_bring_postback', 'bring_postback_url' => 'https://bring.exemplo.com/w', 'bring_postback_secret' => str_repeat('k', 201)], $adm);
        $this->assertEquals(422, $long, 'Chave com mais de 200 caracteres.');
        [$foreign] = $this->http('POST', $hook, ['action' => 'save_bring_postback', 'bring_postback_url' => 'https://bring.exemplo.com/w'], $this->admin('bring-b'));
        $this->assertEquals(403, $foreign, 'Admin de outro workspace não altera.');

        // Sem chave salva não liga.
        self::$pdo->prepare('UPDATE workspaces SET bring_postback_secret_sealed = NULL, bring_postback_enabled = 0 WHERE id = ?')->execute([self::$ws['bring-a']['id']]);
        [$noKey] = $this->http('POST', $hook, ['action' => 'save_bring_postback', 'bring_postback_url' => 'https://bring.exemplo.com/w', 'bring_postback_enabled' => true], $adm);
        $this->assertEquals(422, $noKey);

        $secret = 'Chave-Longa-Do-Bring-' . bin2hex(random_bytes(8));
        [$ok, $saved, $raw] = $this->http('POST', $hook, ['action' => 'save_bring_postback', 'bring_postback_url' => 'https://bring.exemplo.com/webhooks/providers/upscale/9',
            'bring_postback_secret' => $secret, 'bring_postback_enabled' => true], $adm);
        $this->assertEquals(200, $ok);
        $this->assertEquals(['https://bring.exemplo.com/webhooks/providers/upscale/9', true, true], [$saved['bring_postback_url'], $saved['bring_postback_enabled'], $saved['bring_postback_has_secret']]);
        $this->assertFalse(str_contains($raw, $secret), 'A chave não volta na resposta.');
        $col = self::$pdo->prepare('SELECT bring_postback_secret_sealed FROM workspaces WHERE id = ?');
        $col->execute([self::$ws['bring-a']['id']]);
        $sealed = (string)$col->fetchColumn();
        $col->closeCursor(); // SQLite: cursor aberto segura o banco para o servidor
        $this->assertTrue($sealed !== '' && !str_contains($sealed, $secret), 'Guardada cifrada.');

        [, $info, $rawGet] = $this->http('GET', $hook, null, $adm);
        $this->assertEquals('https://bring.exemplo.com/webhooks/providers/upscale/9', $info['bring_postback_url']);
        $this->assertTrue($info['bring_postback_enabled']);
        $this->assertTrue($info['bring_postback_has_secret']);
        $this->assertFalse(str_contains($rawGet, $secret), 'A chave nunca volta no GET.');
        $this->assertFalse(str_contains($rawGet, $sealed), 'Nem cifrada.');

        // Chave vazia mantém a atual; desligar mantém URL e chave.
        [$keep, $kept] = $this->http('POST', $hook, ['action' => 'save_bring_postback', 'bring_postback_url' => 'https://bring.exemplo.com/webhooks/providers/upscale/9',
            'bring_postback_secret' => '', 'bring_postback_enabled' => false], $adm);
        $this->assertEquals(200, $keep);
        $this->assertTrue($kept['bring_postback_has_secret']);
        $this->assertFalse($kept['bring_postback_enabled']);
        $col->execute([self::$ws['bring-a']['id']]);
        $sealedAfter = (string)$col->fetchColumn();
        $col->closeCursor();
        $this->assertEquals($sealed, $sealedAfter, 'Chave vazia mantém a atual.');
        [, $otherWs] = $this->http('GET', $this->hook('bring-b'), null, $this->admin('bring-b'));
        $this->assertEquals([null, false, false], [$otherWs['bring_postback_url'], $otherWs['bring_postback_enabled'], $otherWs['bring_postback_has_secret']], 'Outro workspace não vê nada.');
    }

    public function testPanelTestSendsSignedPing(): void
    {
        $this->configureBring(self::$receiver . '/bring/ping', false);
        [$st, $data] = $this->http('POST', $this->hook(), ['action' => 'test_bring_postback'], $this->admin('bring-a'));
        $this->assertEquals(200, $st);
        $this->assertTrue($data['delivered']);
        $this->assertEquals(201, $data['status_code']);
        $pings = array_values(array_filter(array_map(fn($l) => json_decode($l, true), file(self::$receiverLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)),
            fn($r) => $r['path'] === '/bring/ping'));
        $this->assertEquals(1, count($pings));
        $this->assertEquals(['event' => 'upscale.ping'], json_decode($pings[0]['body'], true));
        $this->assertEquals('sha256=' . hash_hmac('sha256', $pings[0]['body'], self::BRING_SECRET), $pings[0]['headers']['x-upscale-signature']);
        $this->assertFalse(isset($pings[0]['headers']['authorization']));

        // Fora do ar: responde na hora (uma tentativa só no botão de teste).
        self::$pdo->prepare('UPDATE workspaces SET bring_postback_url = ? WHERE id = ?')->execute(['http://127.0.0.1:' . self::freePort() . '/bring', self::$ws['bring-a']['id']]);
        $t0 = microtime(true);
        [$down, $downData] = $this->http('POST', $this->hook(), ['action' => 'test_bring_postback'], $this->admin('bring-a'));
        $this->assertTrue(microtime(true) - $t0 < 1.5, 'Teste do painel não espera as 3 tentativas.');
        $this->assertEquals(200, $down);
        $this->assertFalse($downData['delivered']);
        $this->assertEquals(0, $downData['status_code']);
    }

    /** Banco ainda sem a migração 0061: a baixa segue igual, sem destino Bring, e o painel não quebra. */
    public function testWorkspaceWithoutTheMigrationKeepsWorking(): void
    {
        $dir = self::$tmpDir . '/sem0061';
        @mkdir($dir);
        foreach (glob(realpath(__DIR__ . '/../../migrations') . '/*.sqlite.sql') as $f) {
            if (!str_starts_with(basename($f), '0061_')) copy($f, $dir . '/' . basename($f));
        }
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        (new Migrator($pdo, 'sqlite', $dir))->run();
        array_map('unlink', glob($dir . '/*'));
        @rmdir($dir);

        $pdo->prepare("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status) VALUES ('merchant', 'velho', 'velho', ?, ?, 'active')")
            ->execute([hash('sha256', 'a' . random_int(0, 1e9)), hash('sha256', 'b' . random_int(0, 1e9))]);
        $wsId = (int)$pdo->lastInsertId();
        $this->assertEquals(null, RafflePostback::bringSettings($pdo, $wsId));
        $this->assertEquals(null, RafflePostback::bringTarget($pdo, $wsId));

        $order = (new OrderRepository($pdo))->create(['workspace_id' => $wsId, 'status' => 'pending', 'external_order_id' => 'velho_1', 'total_amount' => 10, 'upsell_amount' => 10]);
        $tx = (new TransactionRepository($pdo))->create(['order_id' => $order['id'], 'type' => 'upsell_order', 'status' => 'pending', 'gateway' => 'mock',
            'gateway_tx_id' => 'mock_velho_' . bin2hex(random_bytes(4)), 'amount' => 10, 'expires_at' => date('Y-m-d H:i:s', time() + 900)]);
        $r = PaymentSettlement::settle($pdo, ['app_env' => 'local', 'postback_secret' => ''], $order, $tx, 'webhook');
        $this->assertEquals('no_url_configured', $r['postback_delivery']);
        $st = $pdo->prepare('SELECT status FROM transactions WHERE id = ?');
        $st->execute([$tx['id']]);
        $this->assertEquals('paid', $st->fetchColumn());
    }

    /** O envio ao Bring nunca lança, mesmo com destino inválido, e registra o motivo. */
    public function testNotifyBringNeverThrowsAndRefusesPrivateAddressOutsideLocal(): void
    {
        $orderId = (int)$this->pendingOrder()['order']['id'];
        $r = PaymentSettlement::notifyBring(self::$pdo, ['app_env' => 'production'], self::$ws['bring-a']['id'], $orderId, null,
            ['event' => 'upsell.quotas_paid', 'order_id' => $orderId, 'signature' => 'x'], ['url' => self::$receiver . '/bring/privado', 'secret' => self::BRING_SECRET]);
        $this->assertFalse($r['delivered']);
        $this->assertEquals(0, $r['attempts'], 'Fora de APP_ENV=local, endereço interno não recebe nada.');
        $this->assertEquals([], array_column($this->received($orderId), 'path'));
        $ev = $this->events($orderId, 'postback_bring');
        $this->assertEquals(1, count($ev));
        $this->assertEquals('127.0.0.1', $ev[0]['url']);
    }
}
