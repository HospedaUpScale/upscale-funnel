<?php

namespace Tests\Integration;

use App\Billing\InvoicePix;
use App\Billing\InvoiceReport;
use App\Database\Migrator;
use App\Pix\Emv\EmvPayloadBuilder;
use App\Pix\PixCharge;
use App\Pix\PixGatewayInterface;
use App\Pix\QrCode\QrEncoder;
use App\Tenancy\Workspace;
use PDO;
use Tests\TestCase;

/** Frente 9: link público da fatura, Pix por fatura (webhook idempotente), snapshot e QR Code. */
class InvoiceReportPixTest extends TestCase
{
    private PDO $pdo;
    private int $ws;

    protected function setUp(): void
    {
        $this->pdo = $this->db();
        $this->pdo->exec("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status) VALUES ('super_admin', 'upScale', 'upscale', 'h1', 'h2', 'active')");
        $this->pdo->exec("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status) VALUES ('merchant', 'Rifa do Anderson', 'anderson', 'h3', 'h4', 'active')");
        $this->ws = (int)$this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO billing_settings (setting_key, setting_value) VALUES ('pix_key', 'financeiro@upscale.com.br')");
    }

    protected function tearDown(): void
    {
        InvoicePix::useGateway(null);
    }

    /** Todas as migrations; se a de outra frente estiver pela metade, só as que este teste precisa. */
    private function db(): PDO
    {
        $dir = dirname(__DIR__, 2) . '/migrations';
        try {
            $pdo = new PDO('sqlite::memory:');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            (new Migrator($pdo, 'sqlite', $dir))->run();
            return $pdo;
        } catch (\Throwable $e) {
            $tmp = sys_get_temp_dir() . '/f9mig_' . bin2hex(random_bytes(4));
            mkdir($tmp);
            foreach (glob($dir . '/*.sqlite.sql') as $f) {
                $n = (int)substr(basename($f), 0, 4);
                if ($n <= 43 || in_array($n, [50, 51], true)) copy($f, $tmp . '/' . basename($f));
            }
            $pdo = new PDO('sqlite::memory:');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            (new Migrator($pdo, 'sqlite', $tmp))->run();
            array_map('unlink', glob($tmp . '/*'));
            rmdir($tmp);
            return $pdo;
        }
    }

    private function invoice(float $amount = 450.0, string $status = 'sent', ?string $due = '2026-12-09', string $from = '2026-11-30', string $to = '2026-12-06'): array
    {
        $this->pdo->prepare('INSERT INTO billing_invoices (workspace_id, period_start, period_end, upsell_revenue, sales_count, commission_pct, amount, status, due_date) VALUES (?, ?, ?, ?, ?, 10, ?, ?, ?)')
            ->execute([$this->ws, $from, $to, $amount * 10, 50, $amount, $status, $due]);
        return \App\Billing\Billing::invoice($this->pdo, (int)$this->pdo->lastInsertId());
    }

    private function gateway(): PixGatewayInterface
    {
        return new class implements PixGatewayInterface {
            public function createCharge(Workspace $workspace, int $orderId, float $amount, string $description, ?string $customerCpf = null, ?string $customerName = null): PixCharge
            {
                $copy = EmvPayloadBuilder::build('chave-gateway', 'UPSCALE', 'SAO PAULO', $amount, 'GW' . $orderId);
                return new PixCharge('gw_' . $orderId . '_' . bin2hex(random_bytes(3)), $copy, '', date('Y-m-d H:i:s', time() + 86400), $amount);
            }
            public function getStatus(string $gatewayTxId): string { return 'pending'; }
        };
    }

    public function testPublicTokenIsLongRandomAndOnePerInvoice(): void
    {
        $a = $this->invoice();
        $b = $this->invoice(100);
        $t1 = InvoiceReport::ensureToken($this->pdo, $a['id']);
        $this->assertTrue((bool)preg_match(InvoiceReport::TOKEN_RE, $t1) && strlen($t1) >= 43, 'Token de 32 bytes em base64url');
        $this->assertEquals($t1, InvoiceReport::ensureToken($this->pdo, $a['id']), 'O mesmo link na segunda vez');
        $this->assertTrue($t1 !== InvoiceReport::ensureToken($this->pdo, $b['id']), 'Cada fatura tem o seu');
        $this->assertEquals($a['id'], InvoiceReport::invoiceByToken($this->pdo, $t1)['id']);
        foreach (['', 'abc', substr($t1, 0, 20), $t1 . "' OR 1=1 --", str_repeat('A', 43)] as $bad) {
            $this->assertTrue(InvoiceReport::invoiceByToken($this->pdo, $bad) === null, 'Token inválido não abre: ' . $bad);
        }
        $t2 = InvoiceReport::rotateToken($this->pdo, $a['id']);
        $this->assertTrue(InvoiceReport::invoiceByToken($this->pdo, $t1) === null, 'Link antigo para de abrir');
        $this->assertEquals($a['id'], InvoiceReport::invoiceByToken($this->pdo, $t2)['id']);
        $this->pdo->exec("UPDATE billing_invoices SET status = 'cancelled' WHERE id = " . $a['id']);
        $this->assertTrue(InvoiceReport::invoiceByToken($this->pdo, $t2) === null, 'Fatura cancelada não abre');
    }

    public function testStaticPixWithoutGatewayCarriesInvoiceId(): void
    {
        $inv = $this->invoice(450);
        $c = InvoicePix::ensure($this->pdo, $inv);
        $this->assertEquals(InvoicePix::STATIC_PROVIDER, $c['provider']);
        $this->assertFalse($c['dynamic']);
        $this->assertStringContains('UPSFAT' . $inv['id'], $c['copy_paste']);
        $this->assertStringContains('5406450.00', $c['copy_paste']);
        $body = substr($c['copy_paste'], 0, -4);
        $this->assertEquals(EmvPayloadBuilder::calculateCRC16($body), substr($c['copy_paste'], -4), 'CRC do BR Code confere');
        $this->assertEquals($c['id'], InvoicePix::ensure($this->pdo, $inv)['id'], 'Uma cobrança por fatura');
        // Pix estático não recebe baixa pelo webhook (baixa manual).
        $r = InvoicePix::handleNotice($this->pdo, ['txid' => 'UPSFAT' . $inv['id'], 'status' => 'paid']);
        $this->assertEquals(404, $r['code']);
    }

    public function testWebhookSignatureAndIdempotentSettlement(): void
    {
        InvoicePix::useGateway($this->gateway(), 'fake', 'segredo-de-teste', \App\Tenancy\Workspace::fromRow($this->pdo->query("SELECT * FROM workspaces WHERE type = 'super_admin'")->fetch(PDO::FETCH_ASSOC)));
        $inv = $this->invoice(450);
        $c = InvoicePix::ensure($this->pdo, $inv);
        $this->assertTrue($c['dynamic'], 'Com gateway: cobrança dinâmica');
        $this->assertTrue((bool)preg_match('/^[A-Za-z0-9]{26,35}$/', $c['txid']), 'txid próprio no padrão do Bacen');

        $body = json_encode(['pix' => [['endToEndId' => 'E123', 'txid' => $c['txid'], 'valor' => '450.00', 'horario' => '2026-12-08T12:00:00Z']]]);
        $this->assertTrue(InvoicePix::verifyNotice('segredo-de-teste', $body, ['X-Signature' => hash_hmac('sha256', $body, 'segredo-de-teste')]));
        $this->assertTrue(InvoicePix::verifyNotice('segredo-de-teste', $body, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $body, 'segredo-de-teste')]));
        $this->assertTrue(InvoicePix::verifyNotice('segredo-de-teste', $body, ['Authorization' => 'Bearer segredo-de-teste']));
        $this->assertFalse(InvoicePix::verifyNotice('segredo-de-teste', $body, ['X-Signature' => hash_hmac('sha256', $body . ' ', 'segredo-de-teste')]), 'Corpo alterado');
        $this->assertFalse(InvoicePix::verifyNotice('segredo-de-teste', $body, []), 'Sem assinatura');
        $this->assertFalse(InvoicePix::verifyNotice('', $body, ['Authorization' => 'Bearer ']), 'Sem segredo configurado nada passa');

        $this->assertEquals('ignored', InvoicePix::handleNotice($this->pdo, ['txid' => $c['txid'], 'status' => 'pending'])['status']);
        $first = InvoicePix::handleNotice($this->pdo, json_decode($body, true));
        $this->assertEquals('paid', $first['status']);
        $this->assertEquals('paid', \App\Billing\Billing::invoice($this->pdo, $inv['id'])['status']);
        for ($i = 0; $i < 3; $i++) {
            $again = InvoicePix::handleNotice($this->pdo, json_decode($body, true));
            $this->assertEquals('already_paid', $again['status'], 'Aviso repetido não dá baixa de novo');
        }
        $paidEvents = array_filter(InvoiceReport::events($this->pdo, $inv['id']), fn($e) => $e['event'] === 'paid');
        $this->assertEquals(1, count($paidEvents), 'Um único evento "paga"');
        $this->assertEquals('paid', InvoicePix::charge($this->pdo, $inv['id'])['status']);

        // Valor menor que a cobrança não dá baixa; txid desconhecido = 404.
        $inv2 = $this->invoice(300);
        $c2 = InvoicePix::ensure($this->pdo, $inv2);
        $this->assertEquals(422, InvoicePix::handleNotice($this->pdo, ['pix' => [['endToEndId' => 'E9', 'txid' => $c2['txid'], 'valor' => '30.00']]])['code']);
        $this->assertTrue(\App\Billing\Billing::invoice($this->pdo, $inv2['id'])['status'] !== 'paid');
        $this->assertEquals(404, InvoicePix::handleNotice($this->pdo, ['txid' => 'NAOEXISTE123', 'status' => 'paid'])['code']);
    }

    public function testSnapshotIsFrozenAfterFirstBuild(): void
    {
        $this->pdo->exec("INSERT INTO upsell_offers (workspace_id, title, offer_role) VALUES ({$this->ws}, 'Booster', 'upsell')");
        $offer = (int)$this->pdo->lastInsertId();
        $order = $this->pdo->prepare("INSERT INTO orders (workspace_id, offer_id, status, upsell_amount, total_amount, paid_at, created_at) VALUES (?, ?, 'paid', ?, ?, ?, ?)");
        $order->execute([$this->ws, $offer, 100, 100, '2026-12-01 15:00:00', '2026-12-01 14:59:00']);
        $order->execute([$this->ws, $offer, 50, 50, '2026-12-03 15:00:00', '2026-12-03 14:59:00']);
        $order->execute([$this->ws, $offer, 40, 40, '2026-11-25 15:00:00', '2026-11-25 14:59:00']); // semana anterior
        $tok = $this->pdo->prepare("INSERT INTO order_access_tokens (token, workspace_id, external_order_id, base_amount, is_paid, expires_at, created_at) VALUES (?, ?, ?, 20, 1, '2027-01-01 00:00:00', '2026-12-01 12:00:00')");
        for ($i = 0; $i < 4; $i++) $tok->execute(['tk' . $i, $this->ws, 'p' . $i]);

        $inv = $this->invoice(15);
        $snap = InvoiceReport::snapshot($this->pdo, $inv);
        $this->assertEquals(150.0, (float)$snap['revenue']);
        $this->assertEquals(2, (int)$snap['sales_count']);
        $this->assertEquals(75.0, (float)$snap['ticket']);
        $this->assertEquals(275.0, (float)$snap['delta_pct'], '150 contra 40 na semana anterior');
        $this->assertEquals(50.0, (float)$snap['booster_rate'], '2 Boosters para 4 compradores da rifa');
        $this->assertEquals(7, count($snap['daily']));
        $this->assertEquals('2026-12-01', $snap['best_day']['day']);
        $this->assertEquals(2, (int)$snap['pix']['generated']);

        $order->execute([$this->ws, $offer, 999, 999, '2026-12-02 15:00:00', '2026-12-02 14:59:00']); // venda atrasada
        $again = InvoiceReport::snapshot($this->pdo, $inv);
        $this->assertEquals(150.0, (float)$again['revenue'], 'Relatório enviado não muda');

        $view = InvoiceReport::view($this->pdo, $inv);
        $this->assertEquals(15.0, round(array_sum(array_column($view['lines'], 'amount')), 2), 'Linhas fecham com o total da fatura');
        $this->assertStringContains('<svg', (string)$view['pix']['qr_svg']);
    }

    public function testQrCodeDecodesBackToThePixPayload(): void
    {
        $payloads = [
            EmvPayloadBuilder::build('financeiro@upscale.com.br', 'UPSCALE', 'SAO PAULO', 1234.56, 'UPSFAT42'),
            EmvPayloadBuilder::build('12345678000190', 'UPSCALE MARKETING LTDA', 'SAO PAULO', 7.5, 'UPSF9X0123456789abcdef0123'),
            'HELLO',
        ];
        foreach ($payloads as $p) {
            $this->assertEquals($p, self::decode(QrEncoder::matrix($p)), 'QR lido de volta = payload');
        }
    }

    public function testRemindersOnDueDateAndTwoDaysLater(): void
    {
        $today = new \DateTimeImmutable('2026-12-10', new \DateTimeZone('America/Sao_Paulo'));
        $due = $this->invoice(100, 'sent', '2026-12-10');
        $late = $this->invoice(200, 'viewed', '2026-12-08');
        $this->invoice(300, 'sent', '2026-12-09');        // 1 dia: nada
        $this->invoice(400, 'paid', '2026-12-10');        // paga: nada
        $list = InvoiceReport::dueReminders($this->pdo, [], $today);
        $this->assertEquals(2, count($list));
        $kinds = array_column($list, 'kind', 'link');
        $this->assertEquals(['due', 'overdue'], array_values($kinds));
        $this->assertStringContains('vence hoje', $list[0]['message']);
        $this->assertStringContains('/r/', $list[1]['message']);
        foreach ($list as $r) InvoiceReport::logEvent($this->pdo, $r['invoice']['id'], 'reminder', ['kind' => $r['kind']]);
        $this->assertEquals(0, count(InvoiceReport::dueReminders($this->pdo, [], $today)), 'Mesmo lembrete não sai duas vezes');
        $this->assertTrue($due['id'] !== $late['id']);
    }

    public function testFirstViewIgnoresLinkPreviewBots(): void
    {
        $inv = $this->invoice();
        $this->assertFalse(InvoiceReport::recordView($this->pdo, $inv['id'], 'WhatsApp/2.23.20.0 A'));
        $this->assertFalse(InvoiceReport::recordView($this->pdo, $inv['id'], 'facebookexternalhit/1.1'));
        $this->assertTrue(InvoiceReport::recordView($this->pdo, $inv['id'], 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)'));
        $this->assertFalse(InvoiceReport::recordView($this->pdo, $inv['id'], 'Mozilla/5.0 (iPhone)'), 'Só a primeira abertura conta');
    }

    // ── Leitor de QR independente do gerador (para o teste): formato, Reed-Solomon e modo byte ──

    private static function decode(array $m): string
    {
        $n = count($m);
        $v = intdiv($n - 17, 4);
        $fmt = 0;
        $coords = [[8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8], [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8]];
        foreach ($coords as $i => [$x, $y]) if ($m[$y][$x]) $fmt |= 1 << $i;
        $found = null;
        for ($d = 0; $d < 32; $d++) {
            $rem = $d;
            for ($i = 0; $i < 10; $i++) $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
            if (((($d << 10) | $rem) ^ 0x5412) === $fmt) $found = $d;
        }
        if ($found === null) throw new \AssertionError('Informação de formato inválida');
        $mask = $found & 7;
        $ecl = [1 => 0, 0 => 1, 3 => 2, 2 => 3][$found >> 3];

        // Mapa dos módulos fixos
        $fn = array_fill(0, $n, array_fill(0, $n, false));
        $mark = function ($x, $y) use (&$fn, $n) { if ($x >= 0 && $y >= 0 && $x < $n && $y < $n) $fn[$y][$x] = true; };
        foreach ([[0, 0], [$n - 8, 0], [0, $n - 8]] as [$ox, $oy]) for ($y = 0; $y < 9; $y++) for ($x = 0; $x < 9; $x++) $mark($ox + $x, $oy + $y);
        for ($y = 0; $y < 9; $y++) for ($x = 0; $x < 8; $x++) { $mark($n - 8 + $x, $y); $mark($x, $n - 8 + $y); }
        for ($i = 0; $i < $n; $i++) { $mark(6, $i); $mark($i, 6); }
        for ($i = 0; $i < 8; $i++) { $mark(8, $n - 1 - $i); $mark($n - 1 - $i, 8); }
        if ($v > 1) {
            $num = intdiv($v, 7) + 2;
            $step = $v === 32 ? 26 : (int)(ceil(($v * 4 + 4) / ($num * 2 - 2)) * 2);
            $pos = [6];
            for ($p = $n - 7; count($pos) < $num; $p -= $step) array_splice($pos, 1, 0, [$p]);
            $last = count($pos) - 1;
            foreach ($pos as $ia => $a) foreach ($pos as $ib => $b) {
                if (($ia === 0 && $ib === 0) || ($ia === 0 && $ib === $last) || ($ia === $last && $ib === 0)) continue; // localizadores
                for ($dy = -2; $dy <= 2; $dy++) for ($dx = -2; $dx <= 2; $dx++) $mark($a + $dx, $b + $dy);
            }
        }
        if ($v >= 7) for ($i = 0; $i < 18; $i++) { $mark($n - 11 + $i % 3, intdiv($i, 3)); $mark(intdiv($i, 3), $n - 11 + $i % 3); }

        $bits = [];
        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right === 6) $right = 5;
            for ($vert = 0; $vert < $n; $vert++) for ($j = 0; $j < 2; $j++) {
                $x = $right - $j;
                $y = ((($right + 1) & 2) === 0) ? $n - 1 - $vert : $vert;
                if (!$fn[$y][$x]) $bits[] = ($m[$y][$x] xor QrEncoder::maskBit($mask, $x, $y)) ? 1 : 0;
            }
        }
        $cw = [];
        for ($i = 0; $i + 8 <= count($bits); $i += 8) { $b = 0; for ($k = 0; $k < 8; $k++) $b = ($b << 1) | $bits[$i + $k]; $cw[] = $b; }

        $rc = new \ReflectionClass(QrEncoder::class);
        $eccLen = $rc->getConstant('ECC_PER_BLOCK')[$ecl][$v];
        $nb = $rc->getConstant('NUM_BLOCKS')[$ecl][$v];
        $raw = count($cw);
        $short = $nb - $raw % $nb;
        $shortLen = intdiv($raw, $nb);
        // de-intercalação: dados primeiro (blocos curtos têm 1 a menos), depois ECC
        $data = array_fill(0, $nb, []);
        $ecc = array_fill(0, $nb, []);
        $maxData = $shortLen - $eccLen + 1;
        $k = 0;
        for ($i = 0; $i < $maxData; $i++) for ($j = 0; $j < $nb; $j++) {
            if ($i === $maxData - 1 && $j < $short) continue;
            $data[$j][] = $cw[$k++];
        }
        for ($i = 0; $i < $eccLen; $i++) for ($j = 0; $j < $nb; $j++) $ecc[$j][] = $cw[$k++];
        // síndromes zero em todos os blocos
        foreach ($data as $j => $d) {
            $all = array_merge($d, $ecc[$j]);
            $alpha = 1;
            for ($s = 0; $s < $eccLen; $s++) {
                $acc = 0;
                foreach ($all as $c) $acc = QrEncoder::gfMul($acc, $alpha) ^ $c;
                if ($acc !== 0) throw new \AssertionError('Reed-Solomon não confere no bloco ' . $j);
                $alpha = QrEncoder::gfMul($alpha, 2);
            }
        }
        $stream = '';
        foreach (array_merge(...$data) as $b) $stream .= str_pad(decbin($b), 8, '0', STR_PAD_LEFT);
        if (substr($stream, 0, 4) !== '0100') throw new \AssertionError('Modo não é byte');
        $cl = $v < 10 ? 8 : 16;
        $len = bindec(substr($stream, 4, $cl));
        $out = '';
        for ($i = 0; $i < $len; $i++) $out .= chr(bindec(substr($stream, 4 + $cl + 8 * $i, 8)));
        return $out;
    }
}
