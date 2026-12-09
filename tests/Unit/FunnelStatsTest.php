<?php

namespace Tests\Unit;

use App\Funnel\FunnelStats;
use Tests\TestCase;

/** Frente 11 · cálculo das transições do funil e da vencedora do teste A/B. */
class FunnelStatsTest extends TestCase
{
    public function testTransitionsAndBiggestLeak(): void
    {
        // 1000 compras → 800 viram o upsell 1 (120 aceitam; 500 viram o downsell) → 300 no upsell 2 → 240 no upsell 3.
        $cols = [
            ['views' => 800, 'accepts' => 120, 'down' => ['views' => 500, 'accepts' => 40]],
            ['views' => 300, 'accepts' => 30, 'down' => null],
            ['views' => 240, 'accepts' => 12, 'down' => null],
        ];
        $t = FunnelStats::transitions($cols, 1000);
        $this->assertEquals(4, count($t['edges']));
        $this->assertEquals(80.0, $t['edges'][0]['passed']);
        $this->assertEquals(200, $t['edges'][0]['left']);
        $this->assertEquals(37.5, $t['edges'][1]['passed']);
        $this->assertEquals(500, $t['edges'][1]['left']);
        $this->assertEquals(1, $t['leak'], 'Do passo 1 para o 2 sai mais gente');
        $this->assertTrue($t['edges'][1]['leak']);
        $this->assertFalse($t['edges'][0]['leak']);
        $this->assertEquals('end', $t['edges'][3]['to']);
        $this->assertFalse($t['edges'][3]['leak'], 'Chegar ao fim não é vazamento');
        $this->assertEquals(['declined' => 680, 'views' => 500, 'passed' => 73.5], $t['down'][0]);
        $this->assertTrue($t['down'][1] === null);
    }

    public function testTransitionsWithoutEntryAndWithMoreViewsDownstream(): void
    {
        $t = FunnelStats::transitions([['views' => 10, 'accepts' => 0, 'down' => null], ['views' => 14, 'accepts' => 0, 'down' => null]], null);
        $this->assertTrue($t['edges'][0]['passed'] === null, 'Sem saber as compras da rifa, a 1ª seta fica sem %');
        $this->assertEquals(100.0, $t['edges'][1]['passed'], 'Mais visitas depois (recarregou a página) não passa de 100%');
        $this->assertEquals(0, $t['edges'][1]['left']);
        $this->assertTrue($t['leak'] === null, 'Ninguém saiu: sem destaque');
        $empty = FunnelStats::transitions([], 50);
        $this->assertEquals(1, count($empty['edges']));
    }

    public function testAbWinnerByAcceptRate(): void
    {
        $r = FunnelStats::abWinner(['offer_id' => 1, 'views' => 100, 'accepts' => 10], ['offer_id' => 2, 'views' => 100, 'accepts' => 15]);
        $this->assertEquals(2, $r['winner']);
        $this->assertTrue($r['confident']);
        $this->assertEquals(10.0, $r['rate_a']);
        $this->assertEquals(15.0, $r['rate_b']);
        $early = FunnelStats::abWinner(['offer_id' => 1, 'views' => 12, 'accepts' => 3], ['offer_id' => 2, 'views' => 100, 'accepts' => 15]);
        $this->assertEquals(1, $early['winner']);
        $this->assertFalse($early['confident'], 'Pouca visita: na frente, mas sem certeza');
        $this->assertTrue(FunnelStats::abWinner(['offer_id' => 1, 'views' => 0, 'accepts' => 0], ['offer_id' => 2, 'views' => 0, 'accepts' => 0])['winner'] === null);
        $this->assertTrue(FunnelStats::abWinner(['offer_id' => 1, 'views' => 50, 'accepts' => 5], ['offer_id' => 2, 'views' => 100, 'accepts' => 10])['winner'] === null, 'Empate');
    }

    public function testPeriodRange(): void
    {
        $today = new \DateTimeImmutable('2026-12-09');
        $this->assertEquals(['2026-12-09', '2026-12-09'], FunnelStats::range('hoje', $today));
        $this->assertEquals(['2026-12-03', '2026-12-09'], FunnelStats::range('7d', $today));
        $this->assertEquals(['2026-11-10', '2026-12-09'], FunnelStats::range('30d', $today));
        $this->assertEquals(['2026-12-03', '2026-12-09'], FunnelStats::range('qualquer', $today));
    }
}
