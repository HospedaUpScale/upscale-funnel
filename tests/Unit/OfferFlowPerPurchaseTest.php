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

    public function testPriorPurchasesCountsPaidOrdersOfSameBuyer(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE order_access_tokens (workspace_id INT, external_order_id TEXT, customer_cpf TEXT, customer_phone TEXT, is_paid INT)');
        $ins = $pdo->prepare('INSERT INTO order_access_tokens VALUES (?, ?, ?, ?, ?)');
        $this->assertEquals(0, OfferFlow::priorPurchases($pdo, 4, '12345678901', '5562999990000', 'A1'), 'Primeira compra');
        $ins->execute([4, 'A1', '12345678901', '5562999990000', 1]);
        $ins->execute([4, 'A1', '12345678901', '5562999990000', 1]); // webhook repetido
        $this->assertEquals(0, OfferFlow::priorPurchases($pdo, 4, '12345678901', '5562999990000', 'A1'), 'O próprio pedido reenviado não conta');
        $this->assertEquals(1, OfferFlow::priorPurchases($pdo, 4, '12345678901', '5562999990000', 'A2'), 'Segunda compra');
        $ins->execute([4, 'X9', '', '5562999990000', 0]); // pendente não conta
        $ins->execute([5, 'Z1', '12345678901', '', 1]);   // outro cliente do upScale não conta
        $ins->execute([4, 'B1', '98765432100', '', 1]);   // outra pessoa não conta
        $this->assertEquals(1, OfferFlow::priorPurchases($pdo, 4, '12345678901', '5562999990000', 'A2'));
        $ins->execute([4, 'A2', '12345678901', '5562999990000', 1]);
        $this->assertEquals(2, OfferFlow::priorPurchases($pdo, 4, '12345678901', '5562999990000', 'A3'), 'Terceira compra');
        $this->assertEquals(2, OfferFlow::priorPurchases($pdo, 4, '', '(62) 99999-0000', 'T1'), 'Sem CPF reconhece pelo telefone, em qualquer formato');
    }
}
