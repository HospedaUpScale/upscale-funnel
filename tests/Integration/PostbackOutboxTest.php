<?php

namespace Tests\Integration;

use App\Repositories\OrderRepository;
use App\Repositories\TransactionRepository;
use App\Support\PaymentSettlement;
use App\Support\PostbackOutbox;
use App\Support\RafflePostback;
use PDO;
use Tests\TestCase;

/**
 * Fila do aviso de cotas pagas para a rifa: a baixa grava o aviso junto com o pagamento,
 * o envio leva sempre a mesma chave de idempotência, e o que falhar é reenviado com espera
 * crescente até desistir com alerta na Central de erros.
 * O envio HTTP é simulado por RafflePostback::$transport — nenhum teste fala com a rifa real.
 */
class PostbackOutboxTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static int $wsId = 0;
    /** @var array<int,array{url:string,headers:array,body:string}> */
    private static array $sent = [];
    /** Resposta da "rifa": código HTTP */
    private static int $reply = 200;
    private const CONFIG = ['app_env' => 'local'];

    protected function setUp(): void
    {
        self::$sent = [];
        self::$reply = 200;
        putenv('POSTBACK_GIVE_UP_HOURS');
        RafflePostback::$transport = function (string $url, array $headers, string $body) {
            self::$sent[] = compact('url', 'headers', 'body');
            return [self::$reply, self::$reply < 300 ? '{"ok":true}' : '{"error":"fora do ar"}'];
        };
        if (self::$pdo) return;

        $root = realpath(__DIR__ . '/../..');
        $db = sys_get_temp_dir() . '/upscale_outbox_' . getmypid() . '.sqlite';
        @unlink($db);
        $env = array_merge(getenv(), ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => $db]);
        $proc = proc_open([PHP_BINARY, $root . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($proc);
        self::$pdo = new PDO('sqlite:' . $db);
        self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        self::$pdo->prepare("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status, postback_url) VALUES ('merchant', 'Rifa', 'outbox-test', 'a', 'b', 'active', ?)")
            ->execute(['https://rifa.example/api/upscale']);
        self::$wsId = (int)self::$pdo->lastInsertId();
        register_shutdown_function(fn() => @unlink($db));
    }

    protected function tearDown(): void
    {
        RafflePostback::$transport = null;
        putenv('POSTBACK_GIVE_UP_HOURS');
    }

    private function pending(): array
    {
        $order = (new OrderRepository(self::$pdo))->create([
            'workspace_id' => self::$wsId, 'status' => 'pending', 'external_order_id' => 'rifa_' . bin2hex(random_bytes(4)),
            'total_amount' => 10, 'upsell_amount' => 10,
        ]);
        $tx = (new TransactionRepository(self::$pdo))->create([
            'order_id' => $order['id'], 'type' => 'upsell_order', 'status' => 'pending', 'gateway' => 'mock', 'amount' => 10,
        ]);
        return ['order' => $order, 'tx' => (new TransactionRepository(self::$pdo))->find((int)$tx['id'])];
    }

    /** Libera a linha da fila para a próxima rodada, como se o tempo de espera tivesse passado. */
    private function makeDue(int $orderId): void
    {
        self::$pdo->prepare('UPDATE postback_outbox SET next_attempt_at = ? WHERE order_id = ?')
            ->execute([gmdate('Y-m-d H:i:s', time() - 1), $orderId]);
    }

    private function header(array $call, string $name): ?string
    {
        foreach ($call['headers'] as $h) {
            if (stripos($h, $name . ':') === 0) return trim(substr($h, strlen($name) + 1));
        }
        return null;
    }

    public function testSettlementQueuesAndDeliversWithIdempotencyKey(): void
    {
        $r = $this->pending();
        $s = PaymentSettlement::settle(self::$pdo, self::CONFIG, $r['order'], $r['tx'], 'pix_test');
        $this->assertTrue($s['settled']);
        $this->assertEquals(1, count(self::$sent), 'O aviso sai na hora da baixa.');
        $this->assertEquals('upscale-order-' . $r['order']['id'], $this->header(self::$sent[0], 'Idempotency-Key'));
        $row = PostbackOutbox::find(self::$pdo, (int)$r['order']['id']);
        $this->assertEquals('delivered', $row['status']);
        $this->assertEquals(1, (int)$row['attempts']);
        $this->assertEquals([], PaymentSettlement::deliverDue(self::$pdo, self::CONFIG), 'Entregue não volta para a fila.');
    }

    public function testFailedDeliveryIsRetriedLaterWithTheSameKey(): void
    {
        $r = $this->pending();
        $id = (int)$r['order']['id'];
        self::$reply = 503;
        PaymentSettlement::settle(self::$pdo, self::CONFIG, $r['order'], $r['tx'], 'pix_test');
        $row = PostbackOutbox::find(self::$pdo, $id);
        $this->assertEquals('pending', $row['status']);
        $this->assertEquals(1, (int)$row['attempts']);
        $this->assertEquals(503, (int)$row['last_status_code']);
        $this->assertTrue($row['next_attempt_at'] > gmdate('Y-m-d H:i:s'), 'Espera antes de tentar de novo.');

        self::$sent = [];
        PaymentSettlement::deliverDue(self::$pdo, self::CONFIG);
        $this->assertEquals(0, count(self::$sent), 'Não reenvia antes da hora.');

        self::$reply = 200;
        $this->makeDue($id);
        $out = PaymentSettlement::deliverDue(self::$pdo, self::CONFIG);
        $this->assertEquals('delivered', $out[$id] ?? null);
        $this->assertEquals('upscale-order-' . $id, $this->header(self::$sent[0], 'Idempotency-Key'), 'Mesma chave no reenvio.');
        $this->assertEquals(2, (int)PostbackOutbox::find(self::$pdo, $id)['attempts']);
        $st = self::$pdo->prepare('SELECT reservation FROM orders WHERE id = ?');
        $st->execute([$id]);
        $this->assertTrue((bool)(json_decode((string)$st->fetchColumn(), true)['raffle_notified'] ?? false), 'O card mostra a rifa avisada.');
    }

    private function raffleAlerts(): int
    {
        $st = self::$pdo->prepare("SELECT COALESCE(SUM(occurrences), 0) FROM error_groups WHERE kind = 'raffle_notify' AND workspace_id = ?");
        $st->execute([self::$wsId]);
        $n = (int)$st->fetchColumn();
        $st->closeCursor();
        return $n;
    }

    public function testAlertsOnTheFirstFailureAndKeepsTrying(): void
    {
        // Regra do CTO: a equipe é avisada já na primeira falha; o sistema segue reenviando sozinho.
        $r = $this->pending();
        $id = (int)$r['order']['id'];
        $before = $this->raffleAlerts();
        self::$reply = 503;
        PaymentSettlement::settle(self::$pdo, self::CONFIG, $r['order'], $r['tx'], 'pix_test');
        $this->assertEquals('pending', PostbackOutbox::find(self::$pdo, $id)['status']);
        $this->assertEquals($before + 1, $this->raffleAlerts(), 'Primeira falha abre alerta na Central de erros.');
        $this->makeDue($id);
        PaymentSettlement::deliverDue(self::$pdo, self::CONFIG);
        $this->assertEquals('pending', PostbackOutbox::find(self::$pdo, $id)['status'], 'Dentro dos 3 dias continua tentando.');
        $this->assertEquals($before + 1, $this->raffleAlerts(), 'Não repete o alerta a cada tentativa.');
    }

    public function testGivesUpAfterThreeDaysAndTheButtonResendsAnyway(): void
    {
        $this->assertEquals(72, PostbackOutbox::giveUpHours(), 'Padrão: 3 dias.');
        $this->assertEquals(3600, PostbackOutbox::backoffSeconds(30), 'No máximo 1 h entre tentativas.');
        $r = $this->pending();
        $id = (int)$r['order']['id'];
        self::$reply = 500;
        PaymentSettlement::settle(self::$pdo, self::CONFIG, $r['order'], $r['tx'], 'pix_test');
        // Pago há mais de 3 dias e a rifa ainda fora do ar: desiste e abre alerta crítico.
        self::$pdo->prepare('UPDATE postback_outbox SET created_at = ? WHERE order_id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 73 * 3600), $id]);
        $before = $this->raffleAlerts();
        $this->makeDue($id);
        $out = PaymentSettlement::deliverDue(self::$pdo, self::CONFIG);
        $this->assertEquals('gave_up', $out[$id] ?? null);
        $this->assertTrue($this->raffleAlerts() > $before, 'Desistência abre alerta na Central de erros.');
        $this->makeDue($id);
        self::$sent = [];
        PaymentSettlement::deliverDue(self::$pdo, self::CONFIG);
        $this->assertEquals(0, count(self::$sent), 'Depois de desistir, não reenvia sozinho.');

        // Aparece na lista de pendências e o botão "Reenviar cotas à rifa" envia na hora.
        $ids = array_map(fn($x) => (int)$x['order_id'], PostbackOutbox::undelivered(self::$pdo, [self::$wsId]));
        $this->assertTrue(in_array($id, $ids, true), 'O pedido aparece entre os não confirmados.');
        $this->assertEquals([], PostbackOutbox::undelivered(self::$pdo, []), 'Sem workspaces visíveis, nada.');
        self::$reply = 200;
        $res = PaymentSettlement::resendNow(self::$pdo, self::CONFIG, $id);
        $this->assertTrue($res['ok']);
        $this->assertEquals('delivered', PostbackOutbox::find(self::$pdo, $id)['status']);
        $this->assertEquals(1, count(self::$sent), 'Um envio, com a mesma chave de idempotência.');
        $this->assertEquals('upscale-order-' . $id, $this->header(self::$sent[0], 'Idempotency-Key'));
        $again = PaymentSettlement::resendNow(self::$pdo, self::CONFIG, $id);
        $this->assertEquals('delivered', $again['status']);
        $this->assertEquals(1, count(self::$sent), 'Já confirmado: não envia de novo.');
        $ids = array_map(fn($x) => (int)$x['order_id'], PostbackOutbox::undelivered(self::$pdo, [self::$wsId]));
        $this->assertFalse(in_array($id, $ids, true));
    }

    public function testNoticeSurvivesACrashBetweenPaymentAndDelivery(): void
    {
        // O processo caiu logo depois da baixa: pagamento gravado, aviso nunca enviado.
        $r = $this->pending();
        $id = (int)$r['order']['id'];
        $this->assertTrue(PaymentSettlement::claim(self::$pdo, $r['order'], $r['tx'], 'webhook'));
        $this->assertEquals(0, count(self::$sent));
        $this->assertEquals('pending', PostbackOutbox::find(self::$pdo, $id)['status'], 'O aviso ficou na fila junto com o pagamento.');

        $this->makeDue($id);
        $out = PaymentSettlement::deliverDue(self::$pdo, self::CONFIG);
        $this->assertEquals('delivered', $out[$id] ?? null);
        $this->assertEquals(1, count(self::$sent));
    }

    public function testSendingRowLeftByDeadProcessReturnsToQueue(): void
    {
        $r = $this->pending();
        $id = (int)$r['order']['id'];
        PaymentSettlement::claim(self::$pdo, $r['order'], $r['tx'], 'webhook');
        // Linha presa em "sending" há 20 minutos (processo morreu no meio do envio).
        self::$pdo->prepare("UPDATE postback_outbox SET status = 'sending', locked_at = ?, next_attempt_at = ? WHERE order_id = ?")
            ->execute([gmdate('Y-m-d H:i:s', time() - 1200), gmdate('Y-m-d H:i:s', time() - 1200), $id]);
        $out = PaymentSettlement::deliverDue(self::$pdo, self::CONFIG);
        $this->assertEquals('delivered', $out[$id] ?? null);
    }

    public function testBackoffGrowsAndIsCapped(): void
    {
        $this->assertEquals(60, PostbackOutbox::backoffSeconds(1));
        $this->assertEquals(120, PostbackOutbox::backoffSeconds(2));
        $this->assertEquals(480, PostbackOutbox::backoffSeconds(4));
        $this->assertEquals(3600, PostbackOutbox::backoffSeconds(20));
    }
}
