<?php

namespace Tests\Unit;

use App\Billing\Billing;
use App\Billing\FinanceOverview;
use App\Billing\SalesLedger;
use Tests\TestCase;

/** Frente 8: modelos de plano de cobrança, mínimo do mês, ciclos e resultado do mês (funções puras). */
class BillingPlansTest extends TestCase
{
    private function plan(array $p): array
    {
        return $p + ['commission_pct' => 0, 'fixed_fee' => 0, 'per_sale_fee' => 0, 'monthly_minimum' => 0, 'sales_base' => 'pages'];
    }

    public function testPercentOfSales(): void
    {
        $r = Billing::computeLines($this->plan(['commission_pct' => 10]), 12345.67, 80);
        $this->assertEquals(1, count($r['lines']));
        $this->assertEquals('sales_pct', $r['lines'][0]['kind']);
        $this->assertEquals(1234.57, $r['total']);
        $this->assertEquals('10% das vendas', Billing::planLabel($this->plan(['commission_pct' => 10])));
    }

    public function testFixedFee(): void
    {
        $r = Billing::computeLines($this->plan(['fixed_fee' => 2000]), 50000, 300);
        $this->assertEquals(2000.0, $r['total']);
        $this->assertEquals('fixed', $r['lines'][0]['kind']);
        $this->assertEquals('R$ 2 mil fixo', Billing::planLabel($this->plan(['fixed_fee' => 2000])));
    }

    public function testPerSale(): void
    {
        $r = Billing::computeLines($this->plan(['per_sale_fee' => 3.5]), 9000, 41);
        $this->assertEquals(143.5, $r['total']);
        $this->assertStringContains('41 vendas', $r['lines'][0]['description']);
        $this->assertEquals('R$ 3,50 por venda', Billing::planLabel($this->plan(['per_sale_fee' => 3.5])));
    }

    public function testCombination(): void
    {
        $plan = $this->plan(['commission_pct' => 5, 'fixed_fee' => 500, 'per_sale_fee' => 1]);
        $r = Billing::computeLines($plan, 10000, 100);
        $this->assertEquals(3, count($r['lines']));
        $this->assertEquals(1100.0, $r['total'], '500 (5%) + 100 (por venda) + 500 (fixo)');
        $this->assertEquals('5% das vendas + R$ 1 por venda + R$ 500 fixo', Billing::planLabel($plan));
    }

    public function testMonthlyMinimumTopUp(): void
    {
        $plan = $this->plan(['commission_pct' => 8, 'monthly_minimum' => 5000]);
        $this->assertEquals('8% das vendas + mín. R$ 5 mil', Billing::planLabel($plan));
        // Sem conferência de mínimo neste período: só a %.
        $this->assertEquals(800.0, Billing::computeLines($plan, 10000, 10)['total']);
        // Fechamento do mês: já faturou 2.000 em outras faturas + 800 desta → completa 2.200.
        $r = Billing::computeLines($plan, 10000, 10, ['month' => '2026-11', 'billed' => 2000]);
        $this->assertEquals(800.0, $r['subtotal']);
        $this->assertEquals(3000.0, $r['total'], 'Mês fecha em 5.000: 2.000 antes + 3.000 desta fatura');
        $last = end($r['lines']);
        $this->assertEquals('minimum', $last['kind']);
        $this->assertEquals(2200.0, $last['amount']);
        $this->assertStringContains('novembro/2026', $last['description']);
        // Mínimo já batido: sem complemento.
        $r = Billing::computeLines($plan, 100000, 10, ['month' => '2026-11', 'billed' => 1000]);
        $this->assertEquals(8000.0, $r['total']);
        $this->assertEquals(1, count($r['lines']));
        // Só mínimo.
        $this->assertEquals('Mínimo de R$ 5 mil por mês', Billing::planLabel($this->plan(['monthly_minimum' => 5000])));
        $this->assertEquals(5000.0, Billing::computeLines($this->plan(['monthly_minimum' => 5000]), 0, 0, ['month' => '2026-11', 'billed' => 0])['total']);
    }

    public function testNewCycles(): void
    {
        $tz = new \DateTimeZone(SalesLedger::TZ);
        $this->assertEquals(['2026-11-16', '2026-11-30'], Billing::periodFor('biweekly', new \DateTimeImmutable('2026-12-01', $tz)));
        $this->assertEquals(['2026-11-16', '2026-11-30'], Billing::periodFor('biweekly', new \DateTimeImmutable('2026-12-15', $tz)));
        $this->assertEquals(['2026-12-01', '2026-12-15'], Billing::periodFor('biweekly', new \DateTimeImmutable('2026-12-16', $tz)));
        $this->assertEquals(['2026-11-01', '2026-11-30'], Billing::periodFor('monthly', new \DateTimeImmutable('2026-12-09', $tz)));
        $this->assertEquals(['2026-12-01', '2026-12-31'], Billing::periodFor('monthly', new \DateTimeImmutable('2027-01-01', $tz)));
        $a = Billing::normalizeAccount(['billing_cycle' => 'biweekly', 'fixed_fee' => '1.500,00', 'monthly_minimum' => 'R$ 5.000', 'per_sale_fee' => '2,5']);
        $this->assertEquals(1500.0, $a['fixed_fee']);
        $this->assertEquals(5000.0, $a['monthly_minimum']);
        $this->assertEquals(2.5, $a['per_sale_fee']);
        $erro = false;
        try { Billing::normalizeAccount(['fixed_fee' => -1]); } catch (\InvalidArgumentException $e) { $erro = true; }
        $this->assertTrue($erro, 'Valor fixo negativo é recusado');
    }

    public function testMonthResultAndWeeks(): void
    {
        $this->assertEquals(6500.0, FinanceOverview::result(10000, 2000, 1500));
        $weeks = FinanceOverview::weekly('2026-12-01', '2026-12-31',
            [['day' => '2026-12-02', 'amount' => 1000.0], ['day' => '2026-12-08', 'amount' => 500.0]],
            [['spent_on' => '2026-12-02', 'amount' => 200.0]],
            [['day' => '2026-12-31', 'amount' => 300.0]]);
        $this->assertEquals('2026-12-01', $weeks[0]['from']);
        $this->assertEquals('2026-12-06', $weeks[0]['to'], 'Primeira semana vai até domingo');
        $this->assertEquals(1000.0, $weeks[0]['in']);
        $this->assertEquals(200.0, $weeks[0]['out']);
        $this->assertEquals(500.0, $weeks[1]['in']);
        $this->assertEquals(300.0, end($weeks)['out']);
    }

    public function testMoneyAndLabels(): void
    {
        $this->assertEquals(1234.56, Billing::money('1.234,56'));
        $this->assertEquals(5000.0, Billing::money('5.000'));
        $this->assertEquals(12.5, Billing::money('12.5'));
        $this->assertEquals('R$ 2,5 mil', Billing::brlShort(2500));
        $m = Billing::maskKey('financeiro@up.com');
        $this->assertTrue(str_starts_with($m, 'fin') && str_ends_with($m, '.com') && !str_contains($m, 'financeiro'), 'Chave Pix mascarada');
    }
}
