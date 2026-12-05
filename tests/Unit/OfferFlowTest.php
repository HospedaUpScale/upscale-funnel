<?php

namespace Tests\Unit;

use App\Campaigns\OfferFlow;
use Tests\TestCase;

class OfferFlowTest extends TestCase
{
    private function flow(bool $noRepeat = true): array
    {
        // Etapa 1: upsell 1 / downsell 2 · Etapa 2: upsell 3 / downsell 4 · Etapa 3: upsell 5 (sem downsell)
        return ['steps' => OfferFlow::normalizeSteps([['upsell' => 1, 'downsell' => 2], ['upsell' => 3, 'downsell' => 4], ['upsell' => 5]]), 'no_repeat' => $noRepeat, 'is_active' => true];
    }

    public function testEntryStartsAtFirstUnseenOffer(): void
    {
        $all = [1, 2, 3, 4, 5];
        $this->assertEquals(1, OfferFlow::entry($this->flow(), $all, []));
        $this->assertEquals(3, OfferFlow::entry($this->flow(), $all, [1, 2]));
        $this->assertTrue((OfferFlow::entry($this->flow(), $all, $all)) === null, 'Viu todas: vai direto para os números');
        $this->assertEquals(1, OfferFlow::entry($this->flow(false), $all, $all), 'Sem "nunca repetir" recomeça');
    }

    public function testDeclineGoesToStepDownsellAndAcceptSkipsIt(): void
    {
        $all = [1, 2, 3, 4, 5];
        $this->assertEquals(2, OfferFlow::next($this->flow(), 1, 'declined', $all, [1]));
        $this->assertEquals(3, OfferFlow::next($this->flow(), 1, 'accepted', $all, [1]));
        $this->assertEquals(3, OfferFlow::next($this->flow(), 2, 'declined', $all, [1, 2]));
        $this->assertEquals(3, OfferFlow::next($this->flow(), 2, 'accepted', $all, [1, 2]));
        $this->assertTrue(OfferFlow::next($this->flow(), 5, 'declined', $all, [5]) === null, 'Última etapa sem downsell: fim');
    }

    public function testSkipsUnpublishedAndSeenOffers(): void
    {
        $this->assertEquals(4, OfferFlow::next($this->flow(), 1, 'accepted', [1, 2, 4, 5], [1]), 'Upsell 3 em rascunho é pulado');
        $this->assertEquals(5, OfferFlow::next($this->flow(), 1, 'accepted', [1, 2, 3, 4, 5], [1, 3, 4]));
    }

    public function testCustomerKeyUsesCpfThenPhoneAndNeverPlainData(): void
    {
        $a = OfferFlow::customerKey(['customer_cpf' => '123.456.789-09', 'customer_phone' => '']);
        $b = OfferFlow::customerKey(['customer_cpf' => '12345678909', 'customer_phone' => '11999998888']);
        $this->assertEquals($a, $b);
        $this->assertEquals(64, strlen($a));
        $this->assertFalse(str_contains($a, '123456'));
        $this->assertEquals(OfferFlow::customerKey(['customer_phone' => '+55 (11) 99999-8888']), OfferFlow::customerKey(['customer_phone' => '11999998888']));
        $this->assertTrue((OfferFlow::customerKey(['customer_phone' => '123'])) === null);
    }

    public function testStepsAreCappedAndCleaned(): void
    {
        $steps = OfferFlow::normalizeSteps(array_fill(0, 9, ['upsell' => 7, 'downsell' => 0]) + [['upsell' => 'x']]);
        $this->assertEquals(OfferFlow::MAX_STEPS, count($steps));
        $this->assertTrue(($steps[0]['downsell']) === null);
    }
}
