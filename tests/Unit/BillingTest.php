<?php

namespace Tests\Unit;

use App\Billing\Billing;
use App\Billing\SalesLedger;
use Tests\TestCase;

class BillingTest extends TestCase
{
    public function testCyclePeriodsAreTheLastClosedPeriod(): void
    {
        $sat = new \DateTimeImmutable('2026-12-05', new \DateTimeZone(SalesLedger::TZ)); // sábado
        $this->assertEquals(['2026-12-04', '2026-12-04'], Billing::periodFor('daily', $sat));
        $this->assertEquals(['2026-11-23', '2026-11-29'], Billing::periodFor('weekly', $sat), 'Semana completa anterior, segunda a domingo');
        $mon = new \DateTimeImmutable('2026-11-30', new \DateTimeZone(SalesLedger::TZ));
        $this->assertEquals(['2026-11-23', '2026-11-29'], Billing::periodFor('weekly', $mon));
        $this->assertTrue(Billing::periodFor('end_of_action', $sat) === null, 'Fim da ação é cobrado na mão');
    }

    public function testCommissionAndAccountValidation(): void
    {
        $this->assertEquals(123.46, Billing::commission(1234.56, 10));
        $a = Billing::normalizeAccount(['commission_pct' => '12,5', 'billing_cycle' => 'daily', 'whatsapp' => '(11) 98765-4321', 'document' => '12.345.678/0001-90']);
        $this->assertEquals(12.5, $a['commission_pct']);
        $this->assertEquals('11987654321', $a['whatsapp']);
        $this->assertEquals('12345678000190', $a['document']);
        foreach ([['commission_pct' => 120], ['billing_cycle' => 'mensal'], ['whatsapp' => '123'], ['document' => '123']] as $bad) {
            $erro = false;
            try { Billing::normalizeAccount($bad); } catch (\InvalidArgumentException $e) { $erro = true; }
            $this->assertTrue($erro, 'Deveria recusar ' . json_encode($bad));
        }
    }

    public function testWhatsappMessageCarriesValuesAndPix(): void
    {
        $inv = ['id' => 7, 'period_start' => '2026-11-23', 'period_end' => '2026-11-29', 'upsell_revenue' => 4500.0, 'sales_count' => 50,
            'commission_pct' => 10.0, 'amount' => 450.0, 'due_date' => '2026-12-07', 'pix_copy_paste' => '000201PIX'];
        $msg = Billing::message($inv, 'Anderson', ['message_intro' => '']);
        $this->assertStringContains('Fatura upScale #7', $msg);
        $this->assertStringContains('23/11/2026 a 29/11/2026', $msg);
        $this->assertStringContains('R$ 4.500,00 em 50 vendas', $msg);
        $this->assertStringContains('Comissão (10%): *R$ 450,00*', $msg);
        $this->assertStringContains('000201PIX', $msg);
        $url = Billing::whatsappUrl('(11) 98765-4321', 'oi');
        $this->assertEquals('https://wa.me/5511987654321?text=oi', $url);
    }

    public function testStaticPixIsAValidBrCode(): void
    {
        $pix = Billing::pixCopyPaste(['pix_key' => 'financeiro@upscale.com', 'merchant_name' => 'UPSCALE', 'merchant_city' => 'SAO PAULO'], 450, 7);
        $this->assertStringContains('br.gov.bcb.pix', $pix);
        $this->assertStringContains('5406450.00', $pix);
        $this->assertStringContains('UPSFAT7', $pix);
    }

    public function testLedgerSummariesByDayAndPage(): void
    {
        $ledger = [
            'raffle' => [['ws' => 4, 'amount' => 100.0, 'day' => '2026-12-01'], ['ws' => 4, 'amount' => 300.0, 'day' => '2026-12-02']],
            'upsell' => [
                ['id' => 1, 'ws' => 4, 'offer_id' => 9, 'amount' => 90.0, 'day' => '2026-12-01', 'test' => false],
                ['id' => 2, 'ws' => 4, 'offer_id' => 10, 'amount' => 10.0, 'day' => '2026-12-01', 'test' => false],
                ['id' => 3, 'ws' => 4, 'offer_id' => 9, 'amount' => 100.0, 'day' => '2026-12-02', 'test' => false],
            ],
            'offers' => [0 => ['id' => 0, 'title' => 'x', 'role' => 'upsell', 'campaign_id' => null],
                9 => ['id' => 9, 'title' => 'Booster', 'role' => 'upsell', 'campaign_id' => 6], 10 => ['id' => 10, 'title' => 'Downsell', 'role' => 'downsell', 'campaign_id' => 6]],
        ];
        $days = SalesLedger::daily($ledger, '2026-12-01', '2026-12-03');
        $this->assertEquals(3, count($days), 'Dias sem venda aparecem zerados');
        $this->assertEquals(200.0, $days[0]['total']);
        $this->assertEquals(50.0, $days[0]['upsell_share'], 'Páginas = 50% do faturamento do dia');
        $this->assertEquals([9 => 90.0, 10 => 10.0], $days[0]['pages']);
        $this->assertEquals(0.0, $days[2]['total']);

        $pages = SalesLedger::byPage($ledger);
        $this->assertEquals(9, $pages[0]['offer_id']);
        $this->assertEquals(190.0, $pages[0]['revenue']);
        $this->assertEquals(95.0, $pages[0]['share_of_pages']);
        $this->assertEquals(31.7, $pages[0]['share_of_total'], '190 de 600');

        $ws = SalesLedger::byWorkspace($ledger)[4];
        $this->assertEquals(400.0, $ws['raffle']);
        $this->assertEquals(200.0, $ws['upsell']);
        $this->assertEquals(33.3, $ws['upsell_share']);
    }

    public function testBrasiliaDayBoundaries(): void
    {
        $this->assertEquals(['2026-12-05 03:00:00', '2026-12-06 03:00:00'], SalesLedger::utcBounds('2026-12-05', '2026-12-05'));
        $this->assertEquals('2026-12-04', SalesLedger::localDay('2026-12-05 02:30:00'), '23:30 de Brasília ainda é o dia anterior');
        $this->assertEquals(['2026-11-28', '2026-12-04'], SalesLedger::previousRange('2026-12-05', '2026-12-11'));
    }
}
