<?php

namespace Tests\Unit;

use App\Ranking\Benchmark;
use Tests\TestCase;

class RankingBenchmarkTest extends TestCase
{
    public function testMedianOddEvenAndEmpty(): void
    {
        $this->assertEquals(3.0, Benchmark::median([5, 1, 3]));
        $this->assertEquals(2.5, Benchmark::median([4, 1, 3, 2]));
        $this->assertEquals(0.0, Benchmark::median([]));
        $this->assertEquals(2.0, Benchmark::median([null, 2, null]), 'Valores sem base (null) ficam fora');
    }

    public function testPercentile(): void
    {
        $v = [10, 20, 30, 40, 50];
        $this->assertEquals(100.0, Benchmark::percentile(50, $v), 'Primeiro isolado = 100');
        $this->assertEquals(0.0, Benchmark::percentile(10, $v), 'Último isolado = 0');
        $this->assertEquals(50.0, Benchmark::percentile(30, $v));
        $this->assertEquals(100.0, Benchmark::percentile(7, [7]), 'Sozinho = 100');
        // Empate conta pela metade: [10, 20, 20] → o 20 tem 1 abaixo + meio empate de 2 outros.
        $this->assertEquals(75.0, Benchmark::percentile(20, [10, 20, 20]));
    }

    public function testPositionsShareTiesAndSkipNulls(): void
    {
        $p = Benchmark::positions([1 => 100.0, 2 => 300.0, 3 => 200.0, 4 => 200.0, 5 => null]);
        $this->assertEquals(1, $p[2]);
        $this->assertEquals(2, $p[3]);
        $this->assertEquals(2, $p[4]);
        $this->assertEquals(4, $p[1]);
        $this->assertFalse(isset($p[5]), 'Sem valor não entra no ranking');
    }

    public function testPositionChange(): void
    {
        $this->assertEquals(3, Benchmark::positionChange(5, 2), 'Subiu 3 posições');
        $this->assertEquals(-2, Benchmark::positionChange(1, 3), 'Caiu 2 posições');
        $this->assertEquals(0, Benchmark::positionChange(4, 4));
        $this->assertTrue(Benchmark::positionChange(null, 1) === null, 'Novo no ranking');
    }

    public function testTiersByTerciles(): void
    {
        $rev = [];
        foreach (range(1, 9) as $i) $rev[$i] = $i * 1000.0;
        $t = Benchmark::tiers($rev);
        $this->assertEquals(['pequeno', 'pequeno', 'pequeno', 'medio', 'medio', 'medio', 'grande', 'grande', 'grande'], array_values(array_map(fn($i) => $t[$i], range(1, 9))));

        // Valores iguais ficam na mesma faixa.
        $t = Benchmark::tiers([1 => 100.0, 2 => 200.0, 3 => 200.0, 4 => 900.0]);
        $this->assertEquals($t[2], $t[3]);
        $this->assertEquals('grande', $t[4]);
        $this->assertEquals('pequeno', $t[1]);

        // Menos de 3 clientes: sem comparação, todos médios.
        $this->assertEquals([1 => 'medio', 2 => 'medio'], Benchmark::tiers([1 => 5.0, 2 => 50.0]));
    }

    public function testMetricValues(): void
    {
        $s = ['raffle' => 1000.0, 'raffle_count' => 200, 'upsell' => 600.0, 'upsell_count' => 30, 'pix_total' => 50, 'pix_paid' => 30, 'total' => 1600.0];
        $this->assertEquals(15.0, Benchmark::metricValue('aceite', $s), '30 upsells ÷ 200 vendas da rifa');
        $this->assertEquals(3.0, Benchmark::metricValue('receita_por_comprador', $s));
        $this->assertEquals(600.0, Benchmark::metricValue('faturamento', $s));
        $this->assertEquals(50.0, Benchmark::metricValue('crescimento', $s, ['upsell' => 400.0]));
        $this->assertTrue(Benchmark::metricValue('aceite', ['raffle_count' => 0, 'upsell_count' => 3] + $s) === null, 'Sem venda da rifa não há aceite');
        $this->assertTrue(Benchmark::metricValue('crescimento', ['upsell' => 0.0] + $s, ['upsell' => 0.0]) === null);
    }

    public function testBuildRanksTiersAndBelowPortfolio(): void
    {
        $today = new \DateTimeImmutable('2026-12-09');
        $r = Benchmark::ranges('7d', $today);
        $this->assertEquals('2026-12-03', $r['from']);
        $this->assertEquals('2026-11-26', $r['prev_from']);

        $clients = [];
        $data = [];
        // 8 clientes; o 8 vende rifa mas quase não converte e tem Pix pago baixo.
        foreach (range(1, 8) as $i) {
            $clients[$i] = "Cliente $i";
            $raffleCount = 100 * $i;
            $upsellCount = $i === 8 ? 2 : (int)round($raffleCount * 0.2);
            $data[$i]['2026-12-08'] = ['raffle' => $raffleCount * 10.0, 'raffle_count' => $raffleCount, 'upsell' => $upsellCount * 30.0, 'upsell_count' => $upsellCount,
                'pix_total' => $i === 8 ? 40 : $upsellCount * 2, 'pix_paid' => $upsellCount];
            // Período anterior: ordem invertida, para testar a variação de posição.
            $data[$i]['2026-11-28'] = ['raffle' => 100.0, 'raffle_count' => 10, 'upsell' => (9 - $i) * 100.0, 'upsell_count' => 9 - $i, 'pix_total' => 0, 'pix_paid' => 0];
        }
        $clients[99] = 'Sem movimento';

        $out = Benchmark::build($clients, $data, $r, 'aceite');
        $this->assertEquals(8, $out['summary']['active'], 'Cliente sem movimento fica fora');
        $this->assertEquals(1, $out['summary']['inactive']);
        $last = end($out['rows']);
        $this->assertEquals(8, $last['workspace_id'], 'Pior aceite fica por último');
        $this->assertEquals(0.0, $last['percentile']);
        $byId = array_column($out['rows'], null, 'workspace_id');
        $this->assertEquals('grande', $byId[7]['tier'], 'Maior faturamento total = porte grande');
        $this->assertEquals('pequeno', $byId[1]['tier'], 'Menor faturamento total = porte pequeno');
        $this->assertEquals(14, count($last['series']));

        $this->assertTrue(count($out['below']) >= 1);
        $this->assertEquals(8, $out['below'][0]['workspace_id']);
        $this->assertStringContains('aceite', $out['below'][0]['reason']);
        $this->assertStringContains('Pix pago baixo', implode(' | ', $out['below'][0]['reasons']));

        $fat = Benchmark::build($clients, $data, $r, 'faturamento');
        $top = $fat['rows'][0];
        $this->assertEquals(7, $top['workspace_id']);
        $this->assertEquals(7, $top['prev_position'], 'No anterior (ordem invertida) o 7 era o 7º');
        $this->assertEquals(6, $top['change'], 'Subiu 6 posições');

        $grande = Benchmark::build($clients, $data, $r, 'faturamento', 'grande');
        foreach ($grande['rows'] as $row) $this->assertEquals('grande', $row['tier']);
        $this->assertEquals(1, $grande['rows'][0]['position']);
        $this->assertEquals($grande['rows'][0]['tier_position'], $grande['rows'][0]['position']);
    }

    public function testReasonsFallback(): void
    {
        $s = ['raffle' => 0.0, 'raffle_count' => 10, 'upsell' => 10.0, 'upsell_count' => 1, 'pix_total' => 0, 'pix_paid' => 0];
        $this->assertEquals(['abaixo da mediana da carteira'], Benchmark::reasons($s, ['aceite' => 10, 'receita_por_comprador' => 1, 'raffle_count' => 10]));
    }
}
