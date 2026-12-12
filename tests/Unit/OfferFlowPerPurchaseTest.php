<?php

namespace Tests\Unit;

use App\Campaigns\OfferFlow;
use PDO;
use Tests\TestCase;

/** Modo "um passo por compra": 1ª compra → passo 1, 2ª → passo 2, 3ª sem passo → sem oferta. */
class OfferFlowPerPurchaseTest extends TestCase
{
    private function flow(bool $perPurchase = true): array
    {
        return ['steps' => OfferFlow::normalizeSteps([['upsell' => 9, 'downsell' => 13], ['upsell' => 17, 'downsell' => 18]]),
            'no_repeat' => false, 'is_active' => true, 'rules' => ['per_purchase' => $perPurchase]];
    }

    public function testEntryFollowsPurchaseNumber(): void
    {
        $all = [9, 13, 17, 18];
        $this->assertEquals(9, OfferFlow::entry($this->flow(), $all, [], null, null, 0), '1ª compra: upsell 1');
        $this->assertEquals(17, OfferFlow::entry($this->flow(), $all, [9, 13], null, null, 1), '2ª compra: upsell 2');
        $this->assertTrue(OfferFlow::entry($this->flow(), $all, [], null, null, 2) === null, '3ª compra: sem oferta');
        $this->assertEquals(9, OfferFlow::entry($this->flow(false), $all, [], null, null, 1), 'Modo antigo ignora o número da compra');
    }

    public function testAcceptEndsFunnelAndDeclineStaysInStep(): void
    {
        $all = [9, 13, 17, 18];
        $this->assertTrue(OfferFlow::next($this->flow(), 9, 'accepted', $all, [9]) === null, 'Pagou o upsell 1: fim (comunidade), não vai para o 2');
        $this->assertEquals(13, OfferFlow::next($this->flow(), 9, 'declined', $all, [9]), 'Recusou upsell 1: downsell 1');
        $this->assertTrue(OfferFlow::next($this->flow(), 13, 'declined', $all, [9, 13]) === null, 'Recusou downsell 1: fim');
        $this->assertTrue(OfferFlow::next($this->flow(), 13, 'accepted', $all, [9, 13]) === null, 'Pagou downsell 1: fim');
        $this->assertEquals(18, OfferFlow::next($this->flow(), 17, 'declined', $all, [17]), 'Recusou upsell 2: downsell 2');
        $this->assertEquals(17, OfferFlow::next($this->flow(false), 9, 'accepted', $all, [9]), 'Modo antigo segue para o passo 2');
    }

    public function testRuleIsNormalized(): void
    {
        $this->assertTrue(OfferFlow::normalizeRules(['per_purchase' => '1'])['per_purchase']);
        $this->assertFalse(OfferFlow::normalizeRules(null)['per_purchase']);
    }

    private function db(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE order_access_tokens (workspace_id INT, external_order_id TEXT, customer_cpf TEXT, customer_phone TEXT, is_paid INT, created_at TIMESTAMP)');
        return $pdo;
    }

    private function add(PDO $pdo, int $ws, string $order, string $cpf, string $phone, int $paid, int $minutesAgo): void
    {
        $pdo->prepare("INSERT INTO order_access_tokens VALUES (?, ?, ?, ?, ?, datetime('now', ?))")
            ->execute([$ws, $order, $cpf, $phone, $paid, '-' . $minutesAgo . ' minutes']);
    }

    public function testStepFollowsPaidPurchasesOfSameBuyer(): void
    {
        $pdo = $this->db();
        $cpf = '12345678901'; $tel = '5562999990000';
        $this->assertEquals(0, OfferFlow::purchaseStep($pdo, 4, $cpf, $tel, 'A1'), 'Primeira compra: passo 1');
        $this->add($pdo, 4, 'A1', $cpf, $tel, 1, 0);
        $this->assertEquals(0, OfferFlow::purchaseStep($pdo, 4, $cpf, $tel, 'A1'), 'O próprio pedido reenviado não conta');
        $this->add($pdo, 4, 'X9', $cpf, $tel, 0, 300); // pendente não conta
        $this->add($pdo, 5, 'Z1', $cpf, $tel, 1, 300); // outro cliente do upScale não conta
        $this->add($pdo, 4, 'B1', '98765432100', '', 1, 300); // outra pessoa não conta
        $this->assertTrue(OfferFlow::purchaseStep($pdo, 4, $cpf, $tel, 'A2') === null, 'Comprou de novo em menos de 20 min: sem oferta');
    }

    public function testTwentyMinuteWindow(): void
    {
        $pdo = $this->db();
        $cpf = '12345678901'; $tel = '5562999990000';
        $this->add($pdo, 4, 'A1', $cpf, $tel, 1, 25);
        $this->assertEquals(1, OfferFlow::purchaseStep($pdo, 4, $cpf, $tel, 'A2'), '25 min depois: passo 2');
        $this->add($pdo, 4, 'A2', $cpf, $tel, 1, 15); // 10 min depois da A1: mesma rodada
        $this->assertTrue(OfferFlow::purchaseStep($pdo, 4, $cpf, $tel, 'A3') === null, '15 min depois da última: sem oferta');
        $pdo->exec("UPDATE order_access_tokens SET created_at = datetime(created_at, '-60 minutes')");
        $this->assertEquals(1, OfferFlow::purchaseStep($pdo, 4, $cpf, $tel, 'A3'), 'Compras a menos de 20 min entre si contam como uma rodada: ainda passo 2');
        $this->add($pdo, 4, 'A3', $cpf, $tel, 1, 30);
        $this->assertEquals(2, OfferFlow::purchaseStep($pdo, 4, $cpf, $tel, 'A4'), 'Terceira rodada: passo 3 (sem passo → sem oferta)');
        $this->assertEquals(2, OfferFlow::purchaseStep($pdo, 4, '', '(62) 99999-0000', 'T1'), 'Sem CPF reconhece pelo telefone, em qualquer formato');
    }
}
