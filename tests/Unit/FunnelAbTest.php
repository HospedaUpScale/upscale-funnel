<?php

namespace Tests\Unit;

use App\Campaigns\OfferFlow;
use App\Funnel\FunnelDefinition;
use Tests\TestCase;

/** Frente 11 · teste A/B por passo: escolha determinística da variante e o caminho do comprador. */
class FunnelAbTest extends TestCase
{
    /** Passo 1: upsell 1 (A) x 9 (B) 50/50, downsell 2 · Passo 2: upsell 3, downsell 4 (A) x 8 (B) 70/30. */
    private function flow(): array
    {
        $steps = OfferFlow::normalizeSteps([['upsell' => 1, 'downsell' => 2], ['upsell' => 3, 'downsell' => 4]]);
        $variants = OfferFlow::validVariants([
            0 => ['upsell' => [['offer_id' => 1, 'weight' => 50], ['offer_id' => 9, 'weight' => 50]]],
            1 => ['downsell' => [['offer_id' => 4, 'weight' => 70], ['offer_id' => 8, 'weight' => 30]]],
        ], $steps);
        return ['id' => 7, 'steps' => $steps, 'no_repeat' => true, 'is_active' => true, 'variants' => $variants, 'rules' => null];
    }

    public function testSameBuyerAlwaysGetsSameVariant(): void
    {
        $opts = [['offer_id' => 1, 'weight' => 50], ['offer_id' => 9, 'weight' => 50]];
        $seed = OfferFlow::buyerSeed('PED-123');
        $first = OfferFlow::pickVariant($opts, $seed, '7|0|upsell');
        for ($i = 0; $i < 20; $i++) $this->assertEquals($first, OfferFlow::pickVariant($opts, $seed, '7|0|upsell'));
        // O número do pedido manda; sem pedido, o token do link.
        $this->assertEquals('pedido:PED-123', OfferFlow::buyerSeed(' PED-123 ', 'tk_abc'));
        $this->assertEquals('token:tk_abc', OfferFlow::buyerSeed('', 'tk_abc'));
        $this->assertTrue(OfferFlow::buyerSeed(null, null) === null);
    }

    public function testWeightsSplitBuyersRoughly(): void
    {
        $opts = [['offer_id' => 1, 'weight' => 70], ['offer_id' => 9, 'weight' => 30]];
        $count = [1 => 0, 9 => 0];
        for ($i = 0; $i < 4000; $i++) $count[OfferFlow::pickVariant($opts, 'pedido:' . $i, 'x')]++;
        $share = $count[9] / 4000 * 100;
        $this->assertTrue($share > 26 && $share < 34, 'B deveria ficar perto de 30%, ficou ' . $share);
        // Peso zero nunca é sorteado.
        for ($i = 0; $i < 200; $i++) $this->assertEquals(1, OfferFlow::pickVariant([['offer_id' => 1, 'weight' => 100], ['offer_id' => 9, 'weight' => 0]], 'p' . $i, 'x'));
    }

    public function testResolveIsConsistentAcrossPagesAndNextFollowsTheAssignedVariant(): void
    {
        $flow = $this->flow();
        $all = [1, 2, 3, 4, 8, 9];
        // Acha um comprador que cai na B do passo 1.
        $seed = null;
        for ($i = 0; $i < 100 && !$seed; $i++) {
            if (OfferFlow::resolve($flow, 'pedido:' . $i)['steps'][0]['upsell'] === 9) $seed = 'pedido:' . $i;
        }
        $this->assertTrue($seed !== null);
        $r = OfferFlow::resolve($flow, $seed);
        $this->assertEquals($r, OfferFlow::resolve($flow, $seed), 'Resolver de novo (outra página) dá o mesmo caminho');
        $this->assertEquals(9, OfferFlow::entry($r, $all, []));
        $this->assertEquals(2, OfferFlow::next($r, 9, 'declined', $all, [9]), 'Recusou a B → downsell do passo');
        $this->assertEquals(3, OfferFlow::next($r, 9, 'accepted', $all, [9]));
    }

    public function testBuyerWhoEnteredByOtherVariantStillMovesOn(): void
    {
        $flow = $this->flow();
        $all = [1, 2, 3, 4, 8, 9];
        // Entrou pela oferta principal (webhook sem número do pedido), mas o sorteio desta página deu B.
        $seed = null;
        for ($i = 0; $i < 100 && !$seed; $i++) {
            if (OfferFlow::resolve($flow, 'token:' . $i)['steps'][0]['upsell'] === 9) $seed = 'token:' . $i;
        }
        $r = OfferFlow::resolve($flow, $seed);
        $this->assertEquals(2, OfferFlow::next($r, 1, 'declined', $all, [1]));
        $this->assertEquals(3, OfferFlow::next($r, 1, 'accepted', $all, [1]));
    }

    public function testFallsBackToOtherVariantWhenAssignedOneIsUnavailable(): void
    {
        $flow = $this->flow();
        $seedB = null;
        for ($i = 0; $i < 100 && !$seedB; $i++) {
            if (OfferFlow::resolve($flow, 'p' . $i)['steps'][0]['upsell'] === 9) $seedB = 'p' . $i;
        }
        $r = OfferFlow::resolve($flow, $seedB);
        $this->assertEquals(1, OfferFlow::entry($r, [1, 2, 3, 4], []), 'B em rascunho → mostra a A');
        $this->assertEquals(1, OfferFlow::entry($r, [1, 2, 3, 4, 9], [9]), 'Já viu a B (nunca repetir) → mostra a A');
        $this->assertEquals(2, OfferFlow::entry($r, [1, 2, 3, 4, 9], [1, 9]));
    }

    public function testVariantsOnlyCountWhenTheyIncludeTheStepOffer(): void
    {
        $steps = OfferFlow::normalizeSteps([['upsell' => 5, 'downsell' => null]]);
        // O painel antigo trocou o upsell do passo para 5: o teste antigo (1 x 9) deixa de valer sozinho.
        $this->assertEquals([], OfferFlow::validVariants([0 => ['upsell' => [['offer_id' => 1, 'weight' => 50], ['offer_id' => 9, 'weight' => 50]]]], $steps));
        $this->assertEquals([], OfferFlow::validVariants([0 => ['downsell' => [['offer_id' => 5, 'weight' => 50], ['offer_id' => 9, 'weight' => 50]]]], $steps));
        $this->assertEquals([], OfferFlow::validVariants([0 => ['upsell' => [['offer_id' => 5, 'weight' => 50]]]], $steps), 'Uma oferta só não é teste');
    }

    public function testFlowWithoutVariantsBehavesAsBefore(): void
    {
        $flow = ['id' => 1, 'steps' => OfferFlow::normalizeSteps([['upsell' => 1, 'downsell' => 2]]), 'no_repeat' => true, 'variants' => []];
        $this->assertEquals($flow, OfferFlow::resolve($flow, 'pedido:1'));
        $this->assertEquals(1, OfferFlow::entry($flow, [1, 2], []));
    }

    public function testEntryRulesTicketAndHours(): void
    {
        $flow = ['steps' => OfferFlow::normalizeSteps([['upsell' => 1]]), 'no_repeat' => false, 'variants' => [],
            'rules' => ['min_ticket' => 50, 'hours' => ['from' => '08:00', 'to' => '22:00']]];
        $noon = new \DateTimeImmutable('2026-12-09 12:00:00', new \DateTimeZone('America/Sao_Paulo'));
        $night = new \DateTimeImmutable('2026-12-09 23:30:00', new \DateTimeZone('America/Sao_Paulo'));
        $this->assertEquals(1, OfferFlow::entry($flow, [1], [], 80.0, $noon));
        $this->assertTrue(OfferFlow::entry($flow, [1], [], 20.0, $noon) === null, 'Compra abaixo do ticket mínimo vai para os números');
        $this->assertEquals(1, OfferFlow::entry($flow, [1], [], null, $noon), 'Ticket desconhecido não barra');
        $this->assertTrue(OfferFlow::entry($flow, [1], [], 80.0, $night) === null, 'Fora do horário');
        // Horário que vira a noite (20h às 2h) e horário em UTC convertido para Brasília.
        $flow['rules'] = ['hours' => ['from' => '20:00', 'to' => '02:00']];
        $this->assertEquals(1, OfferFlow::entry($flow, [1], [], null, $night));
        $this->assertTrue(OfferFlow::entry($flow, [1], [], null, $noon) === null);
        $this->assertEquals(1, OfferFlow::entry($flow, [1], [], null, new \DateTimeImmutable('2026-12-10 02:30:00', new \DateTimeZone('UTC'))), '02:30 UTC = 23:30 em Brasília');
        $this->assertEquals(['min_ticket' => null, 'hours' => null, 'per_purchase' => false], OfferFlow::normalizeRules(['min_ticket' => 'x', 'hours' => ['from' => '25:00', 'to' => '10:00']]));
    }

    public function testDefinitionRoundTripAndWinner(): void
    {
        $def = FunnelDefinition::sanitize(['steps' => [
            ['upsell' => 1, 'downsell' => 2, 'ab' => ['upsell' => ['offer_id' => 9, 'share' => 99], 'downsell' => ['offer_id' => 2, 'share' => 50]]],
            ['upsell' => 0], 'lixo',
        ], 'no_repeat' => '0']);
        $this->assertEquals(1, count($def['steps']));
        $this->assertEquals(95, $def['steps'][0]['ab']['upsell']['share'], 'Divisão fica entre 5% e 95%');
        $this->assertTrue($def['steps'][0]['ab']['downsell'] === null, 'B igual à A não é teste');
        $this->assertFalse($def['no_repeat']);
        $this->assertEquals([[0, 'upsell', 1, 5], [0, 'upsell', 9, 95]], FunnelDefinition::variantRows($def));
        // Publicado → lido de volta pelo OfferFlow → mesma definição.
        $steps = OfferFlow::normalizeSteps(FunnelDefinition::plainSteps($def));
        $groups = [];
        foreach (FunnelDefinition::variantRows($def) as [$i, $role, $id, $w]) $groups[$i][$role][] = ['offer_id' => $id, 'weight' => $w];
        $back = FunnelDefinition::fromFlow(['steps' => $steps, 'no_repeat' => false, 'variants' => OfferFlow::validVariants($groups, $steps), 'rules' => null]);
        $this->assertTrue(FunnelDefinition::same($def, $back));
        $won = FunnelDefinition::useWinner($def, 0, 'upsell', 9);
        $this->assertEquals(9, $won['steps'][0]['upsell']);
        $this->assertTrue($won['steps'][0]['ab']['upsell'] === null);
        $this->assertEquals($def, FunnelDefinition::useWinner($def, 0, 'upsell', 55), 'Oferta de fora do teste não vira vencedora');
        $this->assertEquals('A mesma oferta aparece duas vezes no funil. Cada passo precisa de uma oferta diferente.',
            FunnelDefinition::validate(FunnelDefinition::sanitize(['steps' => [['upsell' => 1, 'ab' => ['upsell' => ['offer_id' => 3]]], ['upsell' => 3]]]), [1, 3]));
        $this->assertTrue(FunnelDefinition::validate($def, [1, 2]) !== null, 'Oferta 9 não é da campanha');
        $this->assertTrue(FunnelDefinition::validate(FunnelDefinition::empty(), [], true) !== null, 'Publicar vazio não pode');
    }
}
