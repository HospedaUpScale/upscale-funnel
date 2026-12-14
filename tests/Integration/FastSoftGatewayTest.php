<?php

namespace Tests\Integration;

use App\Pix\FastSoftGateway;
use App\Pix\FastSoftReconcile;
use App\Pix\FastSoftSync;
use App\Pix\GatewayException;
use App\Pix\GatewayFactory;
use App\Repositories\OrderRepository;
use App\Repositories\TransactionRepository;
use App\Tenancy\Workspace;
use PDO;
use Tests\TestCase;

/**
 * Gateway FastSoft Brasil: monta a cobrança no formato da API, lê o Pix da resposta,
 * e só libera as cotas quando a própria FastSoft confirma o pagamento (uma vez só).
 * A API é simulada por FastSoftGateway::$transport — nenhum teste fala com a FastSoft real.
 */
class FastSoftGatewayTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static int $wsId = 0;
    /** @var array<string,array> transações "na FastSoft" */
    private static array $remote = [];
    private static array $calls = [];

    protected function setUp(): void
    {
        self::$calls = [];
        FastSoftGateway::$transport = function (string $method, string $url, array $headers, ?string $json) {
            self::$calls[] = compact('method', 'url', 'headers', 'json');
            $path = parse_url($url, PHP_URL_PATH);
            if ($method === 'POST' && $path === '/api/user/transactions') {
                $b = json_decode($json, true);
                $id = 'fs_' . bin2hex(random_bytes(5));
                self::$remote[$id] = ['id' => $id, 'status' => 'waiting_payment', 'amount' => $b['amount'],
                    'pix' => ['qrcode' => '00020126580014br.gov.bcb.pix0136' . $id . '5204000053039865802BR6304ABCD', 'expirationDate' => date('c', time() + 86400)]];
                return [200, json_encode(self::$remote[$id])];
            }
            if ($method === 'GET' && preg_match('#^/api/user/transactions/([\w-]+)$#', $path, $m)) {
                return isset(self::$remote[$m[1]]) ? [200, json_encode(self::$remote[$m[1]])] : [404, '{"message":"not found"}'];
            }
            if ($method === 'GET' && $path === '/api/user/transactions') {
                return str_contains(implode("\n", $headers), base64_encode('x:sk_live_valida_123')) ? [200, '{"data":[]}'] : [401, '{"message":"unauthorized"}'];
            }
            return [500, '{}'];
        };
        if (self::$pdo) return;

        $root = realpath(__DIR__ . '/../..');
        $db = sys_get_temp_dir() . '/upscale_fastsoft_' . getmypid() . '.sqlite';
        @unlink($db);
        $env = array_merge(getenv(), ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => $db]);
        $proc = proc_open([PHP_BINARY, $root . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($proc);
        self::$pdo = new PDO('sqlite:' . $db);
        self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        self::$pdo->prepare("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status, gateway_provider, gateway_credentials) VALUES ('merchant', 'FS', 'fs-test', 'a', 'b', 'active', 'fastsoft', ?)")
            ->execute([json_encode(['secret_key' => 'sk_live_valida_123'])]);
        self::$wsId = (int)self::$pdo->lastInsertId();
        register_shutdown_function(fn() => @unlink($db));
    }

    protected function tearDown(): void
    {
        FastSoftGateway::$transport = null;
    }

    private function ws(): Workspace
    {
        $st = self::$pdo->prepare('SELECT * FROM workspaces WHERE id = ?');
        $st->execute([self::$wsId]);
        return Workspace::fromRow($st->fetch());
    }

    private function gateway(): FastSoftGateway
    {
        return new FastSoftGateway(['secret_key' => 'sk_live_valida_123'], ['postback_url' => 'https://x/api/webhook/fastsoft.php?ws=1&k=abc']);
    }

    /** Cria pedido + cobrança FastSoft pendente, como o pix-upsell.php faz. */
    private function pendingCharge(float $amount = 10.0, array $orderExtra = []): array
    {
        $order = (new OrderRepository(self::$pdo))->create($orderExtra + [
            'workspace_id' => self::$wsId, 'status' => 'pending', 'external_order_id' => 'ext_' . bin2hex(random_bytes(4)),
            'total_amount' => $amount, 'upsell_amount' => $amount,
        ]);
        $charge = $this->gateway()->createCharge($this->ws(), (int)$order['id'], $amount, 'Booster 110X', '123.456.789-09', 'Maria', ['phone' => '(62) 99999-0000']);
        $tx = (new TransactionRepository(self::$pdo))->create([
            'order_id' => $order['id'], 'type' => 'upsell_order', 'status' => 'pending', 'gateway' => 'fastsoft',
            'gateway_tx_id' => $charge->gatewayTxId, 'pix_copy_paste' => $charge->copyPaste, 'pix_qr_base64' => $charge->qrBase64,
            'amount' => $amount, 'expires_at' => $charge->expiresAt,
        ]);
        return ['order' => $order, 'tx' => (new TransactionRepository(self::$pdo))->find((int)$tx['id']), 'charge' => $charge];
    }

    public function testCreateChargeSendsCentsBasicAuthAndReturnsPix(): void
    {
        $r = $this->pendingCharge(10.0);
        $call = self::$calls[0];
        $body = json_decode($call['json'], true);
        $this->assertEquals('https://api.fastsoftbrasil.com/api/user/transactions', $call['url']);
        $this->assertTrue(in_array('Authorization: Basic ' . base64_encode('x:sk_live_valida_123'), $call['headers'], true));
        $this->assertEquals(1000, $body['amount']);
        $this->assertEquals('PIX', $body['paymentMethod']);
        $this->assertEquals(['number' => '12345678909', 'type' => 'CPF'], $body['customer']['document']);
        $this->assertEquals('62999990000', $body['customer']['phone']);
        $this->assertEquals('https://x/api/webhook/fastsoft.php?ws=1&k=abc', $body['postbackUrl']);
        $this->assertEquals((string)$r['order']['id'], $body['metadata']['upscale_order_id']);
        $this->assertTrue(str_starts_with($r['charge']->copyPaste, '000201'));
        $this->assertTrue(str_contains(base64_decode($r['charge']->qrBase64) ?: $r['charge']->qrBase64, '<svg') || str_contains($r['charge']->qrBase64, 'svg'));
        $this->assertTrue(strtotime($r['charge']->expiresAt) <= time() + 15 * 60 + 2, 'Validade mostrada é a do upScale (15 min).');
    }

    public function testGatewayErrorBecomesGatewayException(): void
    {
        FastSoftGateway::$transport = fn() => [422, '{"message":"customer.document inválido"}'];
        $thrown = null;
        try { $this->gateway()->createCharge($this->ws(), 1, 10, 'X'); } catch (GatewayException $e) { $thrown = $e; }
        $this->assertTrue($thrown !== null);
        $this->assertTrue(str_contains($thrown->getMessage(), 'customer.document inválido'));
    }

    public function testBuyerFacingChecksWaitLessAndNeverPileUp(): void
    {
        // Consulta rápida (tela do comprador, aviso da FastSoft): uma tentativa só; as rotinas de fundo tentam 3 vezes.
        $calls = 0;
        FastSoftGateway::$transport = function () use (&$calls) { $calls++; return [502, '']; };
        try { GatewayFactory::quickFastSoft(['secret_key' => 'sk_teste'])->fetch('tx_teste_1'); } catch (GatewayException $e) {}
        $this->assertEquals(1, $calls, 'Na requisição do comprador não repete: a próxima rodada tenta.');
        $calls = 0;
        try { (new FastSoftGateway(['secret_key' => 'sk_teste']))->fetch('tx_teste_1'); } catch (GatewayException $e) {}
        $this->assertEquals(3, $calls, 'Rotina de fundo continua paciente.');

        // Vagas: no máximo FASTSOFT_POLL_SLOTS consultas da tela ao mesmo tempo.
        putenv('FASTSOFT_POLL_SLOTS=2');
        try {
            $a = GatewayFactory::pollSlot();
            $b = GatewayFactory::pollSlot();
            $this->assertTrue($a !== null && $b !== null);
            $this->assertEquals(null, GatewayFactory::pollSlot(), 'Sem vaga: a tela responde com o banco, sem esperar a FastSoft.');
            GatewayFactory::releaseSlot($a);
            $c = GatewayFactory::pollSlot();
            $this->assertTrue($c !== null, 'Vaga liberada volta a valer.');
            GatewayFactory::releaseSlot($b);
            GatewayFactory::releaseSlot($c);
        } finally {
            putenv('FASTSOFT_POLL_SLOTS');
        }
    }

    public function testStatusesAreNormalized(): void
    {
        foreach (['paid' => 'paid', 'AUTHORIZED' => 'paid', 'waiting_payment' => 'pending', 'processing' => 'pending',
                  'refunded' => 'refunded', 'chargedback' => 'refunded', 'canceled' => 'expired', 'refused' => 'failed'] as $in => $out) {
            $this->assertEquals($out, FastSoftGateway::normalize($in), "Status $in");
        }
    }

    public function testSyncSettlesOnlyWhenFastSoftSaysPaidAndOnlyOnce(): void
    {
        $r = $this->pendingCharge(10.0);
        $gw = $this->gateway();
        // Ainda aguardando: nada muda.
        $s = FastSoftSync::sync(self::$pdo, [], $gw, $r['tx'], 'fastsoft_webhook');
        $this->assertEquals('pending', $s['status']);
        $this->assertFalse($s['settled']);

        self::$remote[$r['tx']['gateway_tx_id']]['status'] = 'paid';
        $s1 = FastSoftSync::sync(self::$pdo, [], $gw, $r['tx'], 'fastsoft_webhook');
        $s2 = FastSoftSync::sync(self::$pdo, [], $gw, $r['tx'], 'fastsoft_poll'); // mesma cobrança pelo polling, com o registro antigo
        $this->assertTrue($s1['settled']);
        $this->assertFalse($s2['settled']);
        $tx = (new TransactionRepository(self::$pdo))->find((int)$r['tx']['id']);
        $this->assertEquals('paid', $tx['status']);
        $ev = self::$pdo->prepare("SELECT COUNT(*) FROM conversion_events WHERE order_id = ? AND event_name = 'pix_paid'");
        $ev->execute([$r['order']['id']]);
        $this->assertEquals(1, (int)$ev->fetchColumn(), 'Liquida uma vez só.');
    }

    public function testSyncRefusesWhenPaidAmountIsLowerThanCharge(): void
    {
        $r = $this->pendingCharge(10.0);
        self::$remote[$r['tx']['gateway_tx_id']]['status'] = 'paid';
        self::$remote[$r['tx']['gateway_tx_id']]['amount'] = 100; // R$ 1,00
        $s = FastSoftSync::sync(self::$pdo, [], $this->gateway(), $r['tx'], 'fastsoft_webhook');
        $this->assertFalse($s['settled']);
        $this->assertEquals('amount_mismatch', $s['reason']);
        $this->assertEquals('review', $s['status']);
        $tx = (new TransactionRepository(self::$pdo))->find((int)$r['tx']['id']);
        $this->assertEquals('pending', $tx['status'], 'Valor menor: as cotas não são liberadas.');
        $this->assertEquals('amount_lower', $tx['review_reason'], 'Fica "em análise".');
        $this->assertEquals(['cobrado' => 10, 'pago' => 1, 'origem' => 'fastsoft_webhook'], json_decode($tx['review_detail'], true));
        $this->assertTrue(\App\Support\PaymentReview::isUnderReview($tx));
        // Aviso na hora na Central de erros, com cobrado x pago, uma vez só (o aviso e a consulta repetem).
        FastSoftSync::sync(self::$pdo, [], $this->gateway(), $tx, 'fastsoft_poll');
        $st = self::$pdo->prepare("SELECT g.title, g.severity, COUNT(e.id) AS n FROM error_groups g JOIN error_events e ON e.group_id = g.id
            WHERE g.kind = 'pix_review' AND g.workspace_id = ? GROUP BY g.id");
        $st->execute([self::$wsId]);
        $g = $st->fetchAll();
        $this->assertEquals(1, count($g));
        $this->assertEquals(1, (int)$g[0]['n'], 'Um aviso por transação.');
        $this->assertEquals('critical', $g[0]['severity']);
        $ev = json_decode((string)self::$pdo->query("SELECT e.detail FROM error_events e JOIN error_groups g ON g.id = e.group_id WHERE g.kind = 'pix_review' ORDER BY e.id DESC LIMIT 1")->fetchColumn(), true);
        $this->assertEquals(10, $ev['valor_cobrado'] ?? null, 'Detalhe com o valor cobrado.');
        $this->assertEquals(1, $ev['valor_pago'] ?? null, 'Detalhe com o valor pago.');
        $this->assertTrue(\App\Support\PaymentReview::openCount(self::$pdo, self::$wsId) >= 1, 'A Saúde mostra o pagamento em análise.');
    }

    public function testHigherAmountAndDuplicatesStillReleaseQuotasAndWarnTheTeam(): void
    {
        // Pagou MAIOR: libera normal.
        $r = $this->pendingCharge(10.0);
        self::$remote[$r['tx']['gateway_tx_id']]['status'] = 'paid';
        self::$remote[$r['tx']['gateway_tx_id']]['amount'] = 1500;
        $s = FastSoftSync::sync(self::$pdo, [], $this->gateway(), $r['tx'], 'fastsoft_webhook');
        $this->assertTrue($s['settled']);

        // Mesma pessoa, mesma oferta, dois Pix pagos: libera os dois e avisa a equipe.
        $who = ['customer_id' => 777001, 'offer_id' => 888001];
        $a = $this->pendingCharge(10.0, $who);
        $b = $this->pendingCharge(10.0, $who);
        foreach ([$a, $b] as $x) self::$remote[$x['tx']['gateway_tx_id']]['status'] = 'paid';
        $this->assertTrue(FastSoftSync::sync(self::$pdo, [], $this->gateway(), $a['tx'], 'fastsoft_webhook')['settled']);
        $dup = fn() => (int)self::$pdo->query("SELECT COUNT(*) FROM error_groups WHERE kind = 'pix_duplicate'")->fetchColumn();
        $this->assertEquals(0, $dup(), 'O primeiro pagamento não é duplicidade.');
        $this->assertTrue(FastSoftSync::sync(self::$pdo, [], $this->gateway(), $b['tx'], 'fastsoft_webhook')['settled'], 'O segundo também libera.');
        $this->assertEquals(1, $dup(), 'A equipe é avisada para decidir se devolve um.');
        // Confirmação repetida do mesmo Pix não libera de novo nem gera outro aviso.
        $again = FastSoftSync::sync(self::$pdo, [], $this->gateway(), (new TransactionRepository(self::$pdo))->find((int)$b['tx']['id']), 'fastsoft_webhook');
        $this->assertFalse($again['settled']);
        $n = (int)self::$pdo->query("SELECT COUNT(*) FROM error_events e JOIN error_groups g ON g.id = e.group_id WHERE g.kind = 'pix_duplicate'")->fetchColumn();
        $this->assertEquals(1, $n);
    }

    public function testOfferNeedsACheckoutToPublishOrSell(): void
    {
        $this->assertTrue(GatewayFactory::checkoutReady(self::$pdo, self::$wsId), 'FastSoft com chave: pronto.');
        self::$pdo->prepare("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status, gateway_provider) VALUES ('merchant', 'Sem', ?, 'c', 'd', 'active', 'mock')")
            ->execute(['sem-checkout-' . bin2hex(random_bytes(3))]);
        $none = (int)self::$pdo->lastInsertId();
        $this->assertFalse(GatewayFactory::checkoutReady(self::$pdo, $none), 'Sem gateway: não publica nem vende.');
        $this->assertTrue(GatewayFactory::checkoutReady(self::$pdo, $none, 'external_redirect'), 'Checkout externo não depende do Pix.');
        self::$pdo->prepare("UPDATE workspaces SET gateway_provider = 'fastsoft', gateway_credentials = ? WHERE id = ?")->execute([json_encode(['secret_key' => ' ']), $none]);
        $this->assertFalse(GatewayFactory::checkoutReady(self::$pdo, $none), 'Gateway escolhido sem chave não conta.');
        self::$pdo->prepare('UPDATE workspaces SET pix_test_until = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() + 3600), $none]);
        $this->assertTrue(GatewayFactory::checkoutReady(self::$pdo, $none), 'Pix de teste ligado: dá para testar a página.');
        $thrown = null;
        self::$pdo->prepare('UPDATE workspaces SET pix_test_until = NULL WHERE id = ?')->execute([$none]);
        try { GatewayFactory::assertCheckout(self::$pdo, $none); } catch (\InvalidArgumentException $e) { $thrown = $e; }
        $this->assertTrue($thrown !== null && $thrown->getCode() === 409);
    }

    public function testPaymentAfterLocalExpiryStillSettles(): void
    {
        $r = $this->pendingCharge(10.0);
        self::$pdo->prepare("UPDATE transactions SET status = 'expired' WHERE id = ?")->execute([$r['tx']['id']]);
        self::$remote[$r['tx']['gateway_tx_id']]['status'] = 'paid';
        $tx = (new TransactionRepository(self::$pdo))->find((int)$r['tx']['id']);
        $s = FastSoftSync::sync(self::$pdo, [], $this->gateway(), $tx, 'fastsoft_webhook');
        $this->assertTrue($s['settled'], 'Pagou de verdade: libera mesmo após o contador local acabar.');
    }

    public function testRefundAfterSettlementIsDetectedByGatewayNotice(): void
    {
        $r = $this->pendingCharge(10.0);
        self::$remote[$r['tx']['gateway_tx_id']]['status'] = 'paid';
        $this->assertTrue(FastSoftSync::sync(self::$pdo, [], $this->gateway(), $r['tx'], 'fastsoft_webhook')['settled']);

        self::$remote[$r['tx']['gateway_tx_id']]['status'] = 'chargedback';
        $paidTx = (new TransactionRepository(self::$pdo))->find((int)$r['tx']['id']);
        $s = FastSoftSync::sync(self::$pdo, [], $this->gateway(), $paidTx, 'fastsoft_webhook');
        $this->assertEquals('refunded', $s['status']);
        $this->assertFalse($s['settled']);
        $n = (int)self::$pdo->query("SELECT COUNT(*) FROM error_groups WHERE kind = 'pix_refund'")->fetchColumn();
        $this->assertTrue($n >= 1, 'Estorno/contestação depois da baixa precisa abrir aviso na Central de erros.');
        $row = (new TransactionRepository(self::$pdo))->find((int)$r['tx']['id']);
        $this->assertEquals('chargedback', $row['refund_status'], 'O estorno fica gravado na transação.');
        $this->assertTrue(!empty($row['refund_detected_at']));
        $this->assertEquals('paid', $row['status'], 'Status de pagamento não muda até a decisão sobre as cotas.');
        // Novo aviso do mesmo estorno: não duplica o alerta.
        $ev = fn() => (int)self::$pdo->query("SELECT COUNT(*) FROM error_events WHERE event = 'pix_refund'")->fetchColumn();
        $before = $ev();
        FastSoftSync::sync(self::$pdo, [], $this->gateway(), $row, 'fastsoft_webhook');
        $this->assertEquals($before, $ev(), 'O mesmo estorno avisa uma vez só.');
    }

    public function testStaleRecordsCannotSettleTwice(): void
    {
        // Duas confirmações com o mesmo registro "pendente" lido antes da baixa (aviso + consulta simultâneos).
        $r = $this->pendingCharge(10.0);
        $stale = $r['tx'];
        $a = \App\Support\PaymentSettlement::settle(self::$pdo, [], $r['order'], $stale, 'pix_test');
        $b = \App\Support\PaymentSettlement::settle(self::$pdo, [], $r['order'], $stale, 'webhook');
        $this->assertTrue($a['settled']);
        $this->assertFalse($b['settled']);
        $ev = self::$pdo->prepare("SELECT COUNT(*) FROM conversion_events WHERE order_id = ? AND event_name IN ('pix_paid','postback')");
        $ev->execute([$r['order']['id']]);
        $this->assertEquals(2, (int)$ev->fetchColumn(), 'Um pix_paid e um aviso à rifa, nunca dois.');
        $st = self::$pdo->prepare('SELECT status FROM orders WHERE id = ?');
        $st->execute([$r['order']['id']]);
        $this->assertEquals('paid', $st->fetchColumn());
    }

    public function testReconciliationSettlesPaidPixWhoseNoticeNeverArrived(): void
    {
        // Cobrança de 10 minutos atrás, paga na FastSoft, sem aviso e sem consulta da página.
        $old = $this->pendingCharge(10.0);
        self::$pdo->prepare('UPDATE transactions SET created_at = ? WHERE id = ?')
            ->execute([gmdate('Y-m-d H:i:s', time() - 600), $old['tx']['id']]);
        self::$remote[$old['tx']['gateway_tx_id']]['status'] = 'paid';
        // Cobrança recém-criada: ainda não entra na conciliação.
        $fresh = $this->pendingCharge(10.0);
        self::$remote[$fresh['tx']['gateway_tx_id']]['status'] = 'paid';

        $r = FastSoftReconcile::run(self::$pdo, []);
        $this->assertTrue($r['settled'] >= 1);
        $tx = new TransactionRepository(self::$pdo);
        $this->assertEquals('paid', $tx->find((int)$old['tx']['id'])['status']);
        $this->assertEquals('pending', $tx->find((int)$fresh['tx']['id'])['status'], 'Cobrança de menos de 2 minutos fica para a próxima rodada.');
        $ev = self::$pdo->prepare("SELECT COUNT(*) FROM conversion_events WHERE order_id = ? AND event_name = 'pix_paid'");
        $ev->execute([$old['order']['id']]);
        $this->assertEquals(1, (int)$ev->fetchColumn());
        $ev->closeCursor();

        $again = FastSoftReconcile::run(self::$pdo, []);
        $this->assertEquals(0, $again['settled'], 'Pix já liquidado não é liquidado de novo.');
    }

    public function testReconciliationSkipsOldPendingAndKeepsExpiredWindowShort(): void
    {
        $ancient = $this->pendingCharge(10.0);
        self::$pdo->prepare('UPDATE transactions SET created_at = ? WHERE id = ?')
            ->execute([gmdate('Y-m-d H:i:s', time() - 72 * 3600), $ancient['tx']['id']]);
        $expired = $this->pendingCharge(10.0);
        self::$pdo->prepare("UPDATE transactions SET status = 'expired', created_at = ? WHERE id = ?")
            ->execute([gmdate('Y-m-d H:i:s', time() - 5 * 3600), $expired['tx']['id']]);
        self::$remote[$ancient['tx']['gateway_tx_id']]['status'] = 'paid';
        self::$remote[$expired['tx']['gateway_tx_id']]['status'] = 'paid';
        self::$calls = [];
        FastSoftReconcile::run(self::$pdo, []);
        foreach (self::$calls as $c) {
            $this->assertFalse(str_contains($c['url'], (string)$ancient['tx']['gateway_tx_id']), 'Fora da janela de 48 h.');
            $this->assertFalse(str_contains($c['url'], (string)$expired['tx']['gateway_tx_id']), 'Expirado há mais de 3 h.');
        }
    }

    public function testHealthMonitorNeverCreatesRealChargeOnItsOwn(): void
    {
        $m = new \App\Monitor\HealthMonitor(self::$pdo, ['app_key' => 'k'], fn() => [200, 'ok', '']);
        self::$calls = [];
        $r = [];
        foreach ($m->runWorkspace(self::$wsId) as $x) $r[$x['key']] = $x;
        $posts = array_filter(self::$calls, fn($c) => $c['method'] === 'POST');
        $this->assertEquals(0, count($posts), 'A rodada automática não cria cobrança na FastSoft.');
        $this->assertEquals('ok', $r['pix_gateway']['status'] ?? null, 'A conexão continua conferida pela chave.');
        $this->assertTrue(in_array($r['pix_cobranca']['status'] ?? '', ['ok', 'warn'], true));

        self::$calls = [];
        $m->runWorkspace(self::$wsId, true);
        $posts = array_filter(self::$calls, fn($c) => $c['method'] === 'POST');
        $this->assertEquals(1, count($posts), 'Pedido manual na Saúde ainda gera a cobrança de R$ 1.');
    }

    public function testPostbackKeyIsPerWorkspaceAndPerSecret(): void
    {
        $a = GatewayFactory::postbackKey(1, 'sk_a');
        $this->assertEquals(32, strlen($a));
        $this->assertFalse($a === GatewayFactory::postbackKey(2, 'sk_a'));
        $this->assertFalse($a === GatewayFactory::postbackKey(1, 'sk_b'));
        $url = GatewayFactory::postbackUrl(['public_url' => 'https://upscalefunnel.site'], 7, 'sk_a');
        $this->assertEquals('https://upscalefunnel.site/api/webhook/fastsoft.php?ws=7&k=' . GatewayFactory::postbackKey(7, 'sk_a'), $url);
    }

    public function testFactoryPicksFastSoftOnlyWithKeyAndWithoutPixTest(): void
    {
        $this->assertTrue(GatewayFactory::forWorkspace(self::$pdo, [], $this->ws()) instanceof FastSoftGateway);
        self::$pdo->prepare('UPDATE workspaces SET pix_test_until = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() + 3600), self::$wsId]);
        try {
            $this->assertTrue(GatewayFactory::forWorkspace(self::$pdo, [], $this->ws()) instanceof \App\Pix\MockPixGateway, 'Pix de teste ligado usa o simulado.');
        } finally {
            self::$pdo->prepare('UPDATE workspaces SET pix_test_until = NULL WHERE id = ?')->execute([self::$wsId]);
        }
    }

    public function testPingAcceptsOnlyValidKey(): void
    {
        $this->assertTrue($this->gateway()->ping());
        $this->assertFalse((new FastSoftGateway(['secret_key' => 'sk_errada_000']))->ping());
    }
}
