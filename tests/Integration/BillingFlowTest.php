<?php

namespace Tests\Integration;

use App\Billing\Billing;
use App\Billing\FinanceOverview;
use App\Billing\SalesLedger;
use App\Database\Migrator;
use PDO;
use Tests\TestCase;

/** Frente 8: geração do ciclo, idempotência, markPaid, cancelamento, mínimo, snapshot e resultado do mês. */
class BillingFlowTest extends TestCase
{
    private PDO $pdo;
    private int $ws;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        (new Migrator($this->pdo, 'sqlite', dirname(__DIR__, 2) . '/migrations'))->run();
        $this->ws = $this->workspace('Rifa do Teste');
    }

    private function workspace(string $name): int
    {
        $this->pdo->prepare("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash) VALUES ('merchant', ?, ?, 'x', 'y')")
            ->execute([$name, 'ws-' . bin2hex(random_bytes(4))]);
        return (int)$this->pdo->lastInsertId();
    }

    /** Venda paga das páginas num dia de Brasília (meio-dia). */
    private function sale(int $ws, string $day, float $amount): void
    {
        $utc = (new \DateTimeImmutable($day . ' 12:00:00', new \DateTimeZone(SalesLedger::TZ)))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $this->pdo->prepare("INSERT INTO orders (workspace_id, status, upsell_amount, total_amount, paid_at, created_at) VALUES (?, 'paid', ?, ?, ?, ?)")
            ->execute([$ws, $amount, $amount, $utc, $utc]);
    }

    private function count(string $sql, array $args = []): int
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return (int)$st->fetchColumn();
    }

    public function testCycleGenerationIsIdempotentAndFreezesSnapshot(): void
    {
        $tz = new \DateTimeZone(SalesLedger::TZ);
        Billing::saveAccount($this->pdo, $this->ws, ['commission_pct' => 10, 'per_sale_fee' => 1, 'billing_cycle' => 'weekly']);
        $this->sale($this->ws, '2026-11-30', 1000);
        $this->sale($this->ws, '2026-12-02', 500);
        $this->sale($this->ws, '2026-11-24', 200); // semana anterior → comparação
        $today = new \DateTimeImmutable('2026-12-09', $tz); // última semana fechada: 30/11 a 06/12

        $preview = Billing::cyclePreview($this->pdo, $today);
        $this->assertEquals('create', $preview[0]['action']);
        $this->assertEquals(152.0, $preview[0]['amount'], '10% de 1.500 + 2 vendas × R$ 1');

        $r1 = Billing::generateCycle($this->pdo, ['name' => 'Teste'], $today);
        $r2 = Billing::generateCycle($this->pdo, ['name' => 'Teste'], $today);
        $this->assertEquals(1, count($r1['created']));
        $this->assertEquals(0, count($r2['created']), 'Rodar de novo não duplica');
        $this->assertEquals(1, $this->count('SELECT COUNT(*) FROM billing_invoices'));
        $this->assertEquals('exists', Billing::cyclePreview($this->pdo, $today)[0]['action']);

        $id = $r1['created'][0];
        $inv = Billing::invoice($this->pdo, $id);
        $this->assertEquals('open', $inv['status']);
        $this->assertEquals('Rascunho', $inv['status_label']);
        $this->assertEquals('10% das vendas + R$ 1 por venda', $inv['plan_label']);
        $this->assertEquals(2, count(Billing::lines($this->pdo, $id)));

        $snap = Billing::snapshot($this->pdo, $id);
        $this->assertEquals(1500.0, $snap['sales']['pages']);
        $this->assertEquals(7, count($snap['daily']));
        $this->assertEquals(200.0, $snap['previous']['total']);
        $this->assertEquals(650.0, $snap['previous']['delta_total_pct']);
        $this->assertEquals(750.0, $snap['ticket']['pages']);
        $this->assertEquals(152.0, $snap['invoice']['amount']);
        $this->assertTrue(count($snap['highlights']) >= 2, 'Snapshot traz destaques');

        // Venda que chega depois não muda o snapshot congelado.
        $this->sale($this->ws, '2026-12-03', 9999);
        $this->assertEquals(1500.0, Billing::snapshot($this->pdo, $id)['sales']['pages']);

        // Ajuste e desconto recalculam total e snapshot.
        Billing::addLine($this->pdo, $id, 'discount', 'Cortesia', 52, ['name' => 'Teste']);
        $this->assertEquals(100.0, Billing::invoice($this->pdo, $id)['amount']);
        $this->assertEquals(100.0, Billing::snapshot($this->pdo, $id)['invoice']['amount']);
        $this->assertEquals(1500.0, Billing::snapshot($this->pdo, $id)['sales']['pages'], 'Ajuste não refaz as vendas');
        $this->assertTrue($this->count("SELECT COUNT(*) FROM audit_log WHERE entity = 'billing'") >= 3, 'Histórico gravado');
    }

    public function testMarkPaidIsIdempotentAndCancelFreesThePeriod(): void
    {
        $this->sale($this->ws, '2026-12-01', 1000);
        Billing::saveAccount($this->pdo, $this->ws, ['commission_pct' => 10]);
        $inv = Billing::createInvoice($this->pdo, $this->ws, '2026-12-01', '2026-12-01');
        $this->assertTrue(Billing::markPaid($this->pdo, $inv['id'], 'manual', ['proof_url' => '/uploads/w1_comprovante_ab12.png', 'note' => 'Pix recebido', 'actor' => ['name' => 'Lucas']]));
        $this->assertFalse(Billing::markPaid($this->pdo, $inv['id'], 'pix_auto'), 'Segunda baixa não muda nada');
        $paid = Billing::invoice($this->pdo, $inv['id']);
        $this->assertEquals('paid', $paid['status']);
        $this->assertEquals('manual', $paid['paid_source']);
        $this->assertEquals('/uploads/w1_comprovante_ab12.png', $paid['proof_url']);
        $this->assertEquals(1, $this->count("SELECT COUNT(*) FROM audit_log WHERE entity = 'billing' AND action = 'mark_paid'"));

        // Dentro de uma transação do chamador (webhook da frente 9).
        $other = Billing::createInvoice($this->pdo, $this->ws, '2026-12-02', '2026-12-02');
        $this->pdo->beginTransaction();
        $this->assertTrue(Billing::markPaid($this->pdo, $other['id'], 'pix_auto', ['tx_id' => 'E123']));
        $this->pdo->commit();
        $this->assertEquals('E123', Billing::invoice($this->pdo, $other['id'])['gateway_tx_id']);

        // Duplicada é recusada; cancelamento exige motivo e libera o período.
        $dup = false;
        try { Billing::createInvoice($this->pdo, $this->ws, '2026-12-01', '2026-12-01'); } catch (\DomainException $e) { $dup = true; }
        $this->assertTrue($dup, 'Fatura repetida é recusada');
        $semMotivo = false;
        try { Billing::cancel($this->pdo, $inv['id'], ''); } catch (\InvalidArgumentException $e) { $semMotivo = true; }
        $this->assertTrue($semMotivo, 'Cancelar sem motivo é recusado');
        $refunded = Billing::cancel($this->pdo, $inv['id'], 'Cliente pagou em duplicidade', ['name' => 'Lucas']);
        $this->assertEquals('refunded', $refunded['status'], 'Fatura paga vira estorno');
        $this->assertFalse(Billing::markPaid($this->pdo, $inv['id'], 'pix_auto'), 'Estornada não recebe baixa');
        $again = Billing::createInvoice($this->pdo, $this->ws, '2026-12-01', '2026-12-01');
        $this->assertTrue($again['id'] > $inv['id'], 'Período liberado depois do estorno');
    }

    public function testMonthlyMinimumAcrossWeeklyInvoices(): void
    {
        Billing::saveAccount($this->pdo, $this->ws, ['commission_pct' => 10, 'monthly_minimum' => 1000, 'billing_cycle' => 'weekly']);
        $this->sale($this->ws, '2026-11-17', 2000);
        $this->sale($this->ws, '2026-11-25', 3000);
        $w1 = Billing::createInvoice($this->pdo, $this->ws, '2026-11-16', '2026-11-22');
        $this->assertEquals(200.0, $w1['amount'], 'Semana sem fim de mês: sem mínimo');
        $w2 = Billing::createInvoice($this->pdo, $this->ws, '2026-11-23', '2026-11-29');
        $this->assertEquals(300.0, $w2['amount']);
        $w3 = Billing::createInvoice($this->pdo, $this->ws, '2026-11-30', '2026-12-06');
        $this->assertEquals(500.0, $w3['amount'], 'Semana com 30/11 completa o mínimo de novembro: 1.000 − 200 − 300');
        $kinds = array_column(Billing::lines($this->pdo, $w3['id']), 'kind');
        $this->assertEquals(['sales_pct', 'minimum'], $kinds);
        $this->assertEquals(0.0, $w3['subtotal']);
    }

    public function testMonthOverviewResultAndOverdue(): void
    {
        $tz = new \DateTimeZone(SalesLedger::TZ);
        $other = $this->workspace('Outra Rifa');
        $this->sale($this->ws, '2026-12-01', 10000);
        $this->sale($other, '2026-12-01', 4000);
        Billing::saveAccount($this->pdo, $this->ws, ['commission_pct' => 10]);
        Billing::saveAccount($this->pdo, $other, ['commission_pct' => 10]);
        $a = Billing::createInvoice($this->pdo, $this->ws, '2026-12-01', '2026-12-01');
        $b = Billing::createInvoice($this->pdo, $other, '2026-12-01', '2026-12-01');
        Billing::markPaid($this->pdo, $a['id'], 'manual', ['paid_at' => '2026-12-03']);
        Billing::addExpense($this->pdo, ['amount' => '150,00', 'category' => 'trafego', 'description' => 'Teste de campanha', 'spent_on' => '2026-12-04'], ['name' => 'Lucas']);
        $this->pdo->prepare("UPDATE billing_invoices SET due_date = '2026-12-02' WHERE id = ?")->execute([$b['id']]);

        $today = new \DateTimeImmutable('2026-12-09', $tz);
        $this->assertEquals(1, Billing::markOverdue($this->pdo, $today));
        $this->assertEquals(0, Billing::markOverdue($this->pdo, $today), 'Marcar vencidas é idempotente');
        $this->assertEquals('Vencida', Billing::invoice($this->pdo, $b['id'])['status_label']);

        $o = FinanceOverview::overview($this->pdo, '2026-12', $today);
        $this->assertEquals(1000.0, $o['kpis']['received']['amount']);
        $this->assertEquals(400.0, $o['kpis']['receivable']['amount']);
        $this->assertEquals(400.0, $o['kpis']['overdue']['amount']);
        $this->assertEquals(0.0, $o['kpis']['payouts']['amount'], 'Sem tabela de repasses: zero');
        $this->assertEquals(150.0, $o['kpis']['costs']['amount']);
        $this->assertEquals(850.0, $o['kpis']['result']['amount'], 'Resultado = recebido − repasses − custos');
        $this->assertEquals(1000.0, $o['weekly'][0]['in']);
        $this->assertEquals(150.0, $o['weekly'][0]['out']);

        $list = FinanceOverview::invoiceList($this->pdo, ['status' => 'overdue'], $today);
        $this->assertEquals(1, $list['total']);
        $this->assertEquals('Outra Rifa', $list['rows'][0]['workspace_name']);
        $scoped = FinanceOverview::overview($this->pdo, '2026-12', $today, [$other]);
        $this->assertEquals(0.0, $scoped['kpis']['received']['amount'], 'Escopo do gestor só vê os clientes dele');
    }

    /** D-31: a estimativa do painel é a conta da fatura; sem plano não há % presumida; faturado e recebido vêm das faturas. */
    public function testPanelEstimateMatchesTheInvoiceAndNoPlanHasNoDefault(): void
    {
        $this->assertFalse(Billing::account($this->pdo, 987654)['configured']);
        $this->assertEquals('Sem plano', Billing::account($this->pdo, 987654)['plan_label']);
        $this->assertTrue(null === Billing::estimate(Billing::account($this->pdo, 987654), 1000, 10));
        $this->assertTrue(null === Billing::estimate(null, 1000, 10));
        try {
            Billing::createInvoice($this->pdo, 987654, '2026-01-01', '2026-01-07');
            $this->assertTrue(false, 'Sem plano não gera fatura.');
        } catch (\DomainException $e) {
            $this->assertStringContains('sem plano', $e->getMessage());
        }

        $plan = Billing::saveAccount($this->pdo, $this->ws, ['commission_pct' => 10, 'per_sale_fee' => 1, 'sales_base' => 'pages', 'fixed_fee' => 500, 'monthly_minimum' => 9000]);
        $this->assertEquals(110.0, Billing::estimate($plan, 1000, 10, 5000, 50), 'Fixo e mínimo entram só na fatura.');
        $this->assertEquals(660.0, Billing::estimate(['sales_base' => 'all'] + $plan, 1000, 10, 5000, 50));

        $ins = $this->pdo->prepare("INSERT INTO billing_invoices (workspace_id, period_start, period_end, amount, status, paid_at) VALUES (?, ?, ?, ?, ?, ?)");
        $ins->execute([$this->ws, '2025-03-01', '2025-03-07', 100, 'paid', '2025-03-11 01:30:00']); // 10/03 em Brasília
        $ins->execute([$this->ws, '2025-03-08', '2025-03-14', 50, 'sent', null]);
        $ins->execute([$this->ws, '2025-03-15', '2025-03-21', 70, 'refunded', '2025-03-16 12:00:00']);
        $m = Billing::billedAndReceived($this->pdo, [$this->ws], '2025-03-08', '2025-03-31')[$this->ws];
        $this->assertEquals(['invoiced' => 50.0, 'received' => 100.0], $m);
        $this->assertEquals(0.0, Billing::billedAndReceived($this->pdo, [$this->ws], '2025-03-11', '2025-03-31')[$this->ws]['received']);
    }
}
