<?php

namespace Tests\Integration;

use App\Raffle\RaffleEvents;
use PDO;
use Tests\TestCase;

/** Eventos nativos da rifa (order.paid / order.expired): guarda a venda da ação uma vez só e liga à campanha. */
class RaffleEventsTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static int $ws = 0;
    private static string $db = '';
    private static string $token = 'tok_garagem_123456';

    protected function setUp(): void
    {
        if (self::$pdo) return;
        $root = realpath(__DIR__ . '/../..');
        self::$db = sys_get_temp_dir() . '/upscale_raffle_' . getmypid() . '.sqlite';
        @unlink(self::$db);
        $env = array_merge(getenv(), ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => self::$db]);
        $proc = proc_open([PHP_BINARY, $root . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($proc);
        self::$pdo = new PDO('sqlite:' . self::$db);
        self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        self::$pdo->prepare("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status) VALUES ('merchant', 'Garagem', 'garagem-t', ?, 'x', 'active')")
            ->execute([hash('sha256', self::$token)]);
        self::$ws = (int)self::$pdo->lastInsertId();
        self::$pdo->prepare("INSERT INTO campaigns (workspace_id, external_campaign_id, title) VALUES (?, 'prod_216', 'AÇÃO Nº 216')")->execute([self::$ws]);
        register_shutdown_function(fn() => @unlink(self::$db));
    }

    private function paid(string $id, float $total = 52.5): array
    {
        return ['event' => 'order.paid', 'data' => [
            'id' => $id, 'product' => ['id' => 'prod_216', 'title' => 'AÇÃO Nº 216'],
            'user' => ['name' => 'Maria', 'phone' => '(62) 99999-0000', 'email' => 'm@x.com', 'cpf' => '123.456.789-09'],
            'quantity' => 150, 'price' => 0.49, 'subtotal' => 73.5, 'discount' => 21, 'total' => $total,
            'discountCode' => 'DOBRO', 'createdAt' => '2026-12-11T15:30:00-03:00', 'params' => ['utm_source' => 'fb', 'utm_campaign' => 'kit7'], 'numbers' => [1, 2, 3],
        ]];
    }

    private function sale(string $id): array
    {
        $st = self::$pdo->prepare('SELECT * FROM raffle_sales WHERE external_order_id = ?');
        $st->execute([$id]);
        return $st->fetchAll();
    }

    public function testPaidIsStoredOnceAndLinkedToCampaign(): void
    {
        $ev = new RaffleEvents(self::$pdo);
        $r1 = $ev->handle(self::$ws, $this->paid('ord_1'));
        $r2 = $ev->handle(self::$ws, $this->paid('ord_1')); // reenvio da rifa
        $this->assertEquals('success', $r1['status']);
        $this->assertEquals('paid', $r2['sale_status']);
        $rows = $this->sale('ord_1');
        $this->assertEquals(1, count($rows));
        $this->assertEquals(52.5, (float)$rows[0]['total']);
        $this->assertEquals(150, (int)$rows[0]['quantity']);
        $this->assertTrue($rows[0]['campaign_id'] !== null, 'Ligada à campanha pelo id da ação.');
        $this->assertTrue($rows[0]['buyer_phone'] === null && $rows[0]['buyer_name'] === null, 'Nada do comprador em claro.');
        $this->assertEquals(64, strlen((string)$rows[0]['buyer_hash']));
        $this->assertEquals(0.49, (float)$rows[0]['unit_price']);
        $this->assertTrue($rows[0]['paid_at'] !== null);
        $this->assertEquals('2026-12-11 18:30:00', $rows[0]['sold_at'], 'Data da venda na rifa, em UTC.');
    }

    public function testLateExpiredDoesNotUndoPayment(): void
    {
        $ev = new RaffleEvents(self::$pdo);
        $ev->handle(self::$ws, $this->paid('ord_2'));
        $r = $ev->handle(self::$ws, ['event' => 'order.expired', 'data' => ['id' => 'ord_2']]);
        $this->assertEquals('paid', $r['sale_status']);
        $this->assertEquals('paid', $this->sale('ord_2')[0]['status']);
    }

    public function testCreateThenExpired(): void
    {
        $ev = new RaffleEvents(self::$pdo);
        $ev->handle(self::$ws, ['type' => 'order.create', 'data' => ['id' => 'ord_3', 'total' => '14,70', 'quantity' => 30]]);
        $ev->handle(self::$ws, ['event' => 'order.expired', 'data' => ['id' => 'ord_3']]);
        $row = $this->sale('ord_3')[0];
        $this->assertEquals('expired', $row['status']);
        $this->assertEquals(14.7, (float)$row['total'], 'Mantém o valor do order.create.');
    }

    public function testUnknownAndUserEventsAreIgnored(): void
    {
        $ev = new RaffleEvents(self::$pdo);
        $this->assertEquals('ignored', $ev->handle(self::$ws, ['event' => 'user.create', 'data' => ['id' => 'u1']])['status']);
        $this->assertEquals('ignored', $ev->handle(self::$ws, ['event' => 'coisa.nova', 'data' => ['id' => 'x']])['status']);
    }

    public function testSaleLinksRaffleActionAndBackfillsNativeSales(): void
    {
        // Evento nativo chega antes de a campanha saber o ID da ação na rifa.
        $p = $this->paid('ord_link');
        $p['data']['product'] = ['id' => 'acao_999', 'title' => 'AÇÃO Nº 999'];
        (new RaffleEvents(self::$pdo))->handle(self::$ws, $p);
        $this->assertTrue($this->sale('ord_link')[0]['campaign_id'] === null);

        // Campanha da equipe com ID provisório; a venda manda o ID do upScale + o ID da ação.
        self::$pdo->prepare("INSERT INTO campaigns (workspace_id, external_campaign_id, title) VALUES (?, 'camp_default', 'Garagem')")->execute([self::$ws]);
        $cid = (int)self::$pdo->lastInsertId();
        $got = \App\Campaigns\CampaignLink::resolve(self::$pdo, self::$ws, (string)$cid, 'acao_999', 'AÇÃO Nº 999', 'sorteamos');
        $this->assertEquals($cid, $got);
        $st = self::$pdo->prepare('SELECT external_campaign_id, title FROM campaigns WHERE id = ?'); $st->execute([$cid]); $c = $st->fetch();
        $this->assertEquals('acao_999', $c['external_campaign_id']);
        $this->assertEquals('Garagem', $c['title'], 'Não troca o nome que a equipe deu.');
        $this->assertEquals($cid, (int)$this->sale('ord_link')[0]['campaign_id'], 'Venda nativa anterior ligada à campanha.');
    }

    public function testSaleOfNewActionCreatesCampaignOnlyWithIdAndTitle(): void
    {
        $this->assertTrue(\App\Campaigns\CampaignLink::resolve(self::$pdo, self::$ws, 'acao_sem_nome') === null, 'Sem título não cria.');
        $id = \App\Campaigns\CampaignLink::resolve(self::$pdo, self::$ws, 'acao_nova', '', 'AÇÃO Nº 300', 'sorteamos');
        $again = \App\Campaigns\CampaignLink::resolve(self::$pdo, self::$ws, 'acao_nova', '', 'AÇÃO Nº 300', 'sorteamos');
        $this->assertTrue($id > 0);
        $this->assertEquals($id, $again, 'Segunda venda da mesma ação usa a mesma campanha.');
    }

    public function testOldEventsAddressStillWorks(): void
    {
        $this->assertTrue(is_file(realpath(__DIR__ . '/../..') . '/api/v1/sorteamos-events.php'));
    }

    public function testHttpAcceptsSorteamosAuthHeaderAndRejectsWrongToken(): void
    {
        $root = realpath(__DIR__ . '/../..');
        $port = 38400 + random_int(0, 500);
        $env = array_merge(getenv(), ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => self::$db]);
        $srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", 'router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p, $root, $env);
        usleep(400000);
        try {
            $call = function (string $method, array $headers, ?array $body) use ($port) {
                $ch = curl_init("http://127.0.0.1:$port/api/v1/raffle-events.php");
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers)]);
                if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
                $out = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                return [$code, json_decode((string)$out, true)];
            };
            [$c0, $b0] = $call('GET', [], null);
            $this->assertEquals(200, $c0, 'Endereço no ar.');
            [$c1] = $call('POST', ['X-AUTH-WEBHOOK: errado'], $this->paid('ord_http'));
            $this->assertEquals(401, $c1);
            [$c2, $b2] = $call('POST', ['X-AUTH-WEBHOOK: ' . self::$token], $this->paid('ord_http'));
            $this->assertEquals(200, $c2);
            $this->assertEquals('paid', $b2['sale_status'] ?? ($b2['data']['sale_status'] ?? null));
        } finally {
            proc_terminate($srv);
        }
    }

    public function testEventNamesInAnyFormat(): void
    {
        $cases = ['order.paid' => 'order.paid', 'ORDER_PAID' => 'order.paid', 'order:paid' => 'order.paid', 'orderPaid' => 'order.paid',
            'order/paid' => 'order.paid', 'pedido.pago' => 'order.paid', 'order.approved' => 'order.paid', 'Order Paid' => 'order.paid',
            'order.created' => 'order.create', 'ORDER_CREATE' => 'order.create', 'order.expired' => 'order.expired', 'order.cancelled' => 'order.expired',
            'user.created' => 'user.create', 'USER_CREATE' => 'user.create', 'webhook.test' => 'test', 'PING' => 'test'];
        foreach ($cases as $in => $out) $this->assertEquals($out, RaffleEvents::normalizeEvent($in), $in);
    }

    public function testEventFoundInOtherFieldsHeaderOrStatus(): void
    {
        $ev = new RaffleEvents(self::$pdo);
        $base = $this->paid('ord_fmt_1')['data'];
        $r = $ev->handle(self::$ws, ['type' => 'ORDER_PAID', 'data' => $base]);
        $this->assertEquals('success', $r['status'], 'type em maiúsculas');
        $r = $ev->handle(self::$ws, ['data' => $base + []], 'order.paid');
        $this->assertEquals('success', $r['status'], 'nome no cabeçalho');
        $r = $ev->handle(self::$ws, ['order' => ['id' => 'ord_fmt_2', 'status' => 'paid', 'total' => 10, 'product' => ['id' => 'prod_216']]]);
        $this->assertEquals('order.paid', $r['event'], 'sem nome: pelo status do pedido');
        $this->assertEquals('ord_fmt_2', $r['order_id']);
        $r = $ev->handle(self::$ws, [['event' => 'order.paid', 'data' => ['id' => 'ord_fmt_3', 'total' => 5]]]);
        $this->assertEquals('success', $r['status'], 'lista com um evento');
        $r = $ev->handle(self::$ws, ['event' => 'webhook.test']);
        $this->assertEquals('ok', $r['status'], 'teste do painel');
        $r = $ev->handle(self::$ws, ['event' => 'refund.requested', 'data' => ['id' => 1]]);
        $this->assertEquals('ignored', $r['status']);
        $this->assertEquals('refund.requested', $r['received_event']);
        $this->assertTrue(in_array('event', $r['received_keys'], true), 'mostra os campos recebidos para ajustar');
        $r = $ev->handle(self::$ws, ['name' => 'Maria Silva', 'type' => 'pix', 'event' => 'order.paid', 'data' => ['id' => 'ord_fmt_4', 'total' => 1]]);
        $this->assertEquals('success', $r['status'], 'nome do comprador não vira evento');
    }

    public function testIntegrationActivatedAndCampaignSync(): void
    {
        $ev = new RaffleEvents(self::$pdo);
        $r = $ev->handle(self::$ws, ['event' => 'integration.activated', 'data' => []]);
        $this->assertEquals('ok', $r['status']);
        $r = $ev->handle(self::$ws, ['event' => 'campaign.create', 'data' => ['id' => 'acao_sync_1', 'title' => 'AÇÃO SYNC', 'price' => '0,49', 'status' => 'active']]);
        $this->assertEquals('success', $r['status']);
        $this->assertEquals('created', $r['campaign']);
        $id = $r['campaign_id'];
        $row = self::$pdo->query('SELECT * FROM campaigns WHERE id = ' . (int)$id)->fetch();
        $this->assertEquals('acao_sync_1', $row['external_campaign_id']);
        $this->assertEquals(0.49, (float)$row['ticket_price']);
        $r = $ev->handle(self::$ws, ['event' => 'CAMPAIGN_UPDATED', 'data' => ['campaign' => ['id' => 'acao_sync_1', 'name' => 'AÇÃO SYNC (nova)', 'status' => 'finished']]]);
        $this->assertEquals('updated', $r['campaign']);
        $this->assertEquals($id, $r['campaign_id'], 'mesma campanha, não duplica');
        $row = self::$pdo->query('SELECT * FROM campaigns WHERE id = ' . (int)$id)->fetch();
        $this->assertEquals('ended', $row['status']);
        $this->assertEquals('AÇÃO SYNC (nova)', $row['title']);
        // Venda que chegou antes da campanha passa a contar nela
        $ev->handle(self::$ws, ['event' => 'order.paid', 'data' => ['id' => 'ord_c1', 'total' => 3, 'product' => ['id' => 'acao_777']]]);
        $r = $ev->handle(self::$ws, ['event' => 'campaign.create', 'data' => ['id' => 'acao_777', 'title' => 'Ação 777']]);
        $this->assertEquals($r['campaign_id'], (int)$this->sale('ord_c1')[0]['campaign_id']);
        // Campanha que já tem ação não troca de ação
        $r = $ev->handle(self::$ws, ['event' => 'campaign.create', 'data' => ['id' => 'outra', 'title' => 'AÇÃO Nº 216']]);
        $this->assertEquals('created', $r['campaign'], 'AÇÃO Nº 216 já está ligada a prod_216: cria outra');
    }

    public function testCampaignSyncLinksTeamCampaignWithFunnel(): void
    {
        self::$pdo->prepare("INSERT INTO campaigns (workspace_id, external_campaign_id, title) VALUES (?, 'camp_default', 'Campanha da equipe')")->execute([self::$ws]);
        $cid = (int)self::$pdo->lastInsertId();
        self::$pdo->prepare("INSERT INTO offer_flows (workspace_id, campaign_id, steps, no_repeat, is_active) VALUES (?, ?, '[]', 0, 1)")->execute([self::$ws, $cid]);
        $r = (new RaffleEvents(self::$pdo))->handle(self::$ws, ['event' => 'campaign.create', 'data' => ['id' => 'acao_real_216', 'title' => 'AÇÃO REAL']]);
        $this->assertEquals($cid, $r['campaign_id'], 'Liga à campanha da equipe que tem funil');
        $this->assertEquals('updated', $r['campaign']);
        $row = self::$pdo->query('SELECT external_campaign_id, title FROM campaigns WHERE id = ' . $cid)->fetch();
        $this->assertEquals('acao_real_216', $row['external_campaign_id']);
        $this->assertEquals('Campanha da equipe', $row['title'], 'Não troca o nome');
        $again = (new RaffleEvents(self::$pdo))->handle(self::$ws, ['event' => 'campaign.create', 'data' => ['id' => 'acao_real_216', 'title' => 'AÇÃO REAL']]);
        $this->assertEquals($cid, $again['campaign_id']);
    }
}
