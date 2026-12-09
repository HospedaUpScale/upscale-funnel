<?php

namespace Tests\Unit;

use App\Partners\Ledger;
use App\Partners\Partners;
use App\Partners\Payouts;
use PDO;
use Tests\TestCase;

/** Frente 10: cálculo da parte do parceiro, divisão, estorno, lotes e isolamento. */
class PartnersLedgerTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $dir = dirname(__DIR__, 2) . '/migrations/';
        foreach (['0001_workspaces', '0029_audit_log', '0041_billing', '0052_partners'] as $m) {
            $this->pdo->exec(file_get_contents($dir . $m . '.sqlite.sql'));
        }
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY, name TEXT, email TEXT)");
    }

    private function client(string $name): int
    {
        $this->pdo->prepare("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash) VALUES ('merchant', ?, ?, 'x', 'y')")
            ->execute([$name, strtolower(str_replace(' ', '-', $name)) . '-' . mt_rand()]);
        return (int)$this->pdo->lastInsertId();
    }

    private function partner(string $name, $pct, string $base = 'agency_revenue'): int
    {
        return Partners::create($this->pdo, ['name' => $name, 'pct' => $pct, 'base' => $base, 'valid_from' => '2026-01-01'])['id'];
    }

    private function invoice(int $ws, float $gmv, float $fee, string $status = 'open', string $end = '2026-12-06'): int
    {
        $this->pdo->prepare('INSERT INTO billing_invoices (workspace_id, period_start, period_end, upsell_revenue, sales_count, commission_pct, amount, status, due_date) VALUES (?, ?, ?, ?, 1, 10, ?, ?, ?)')
            ->execute([$ws, '2026-11-30', $end, $gmv, $fee, $status, '2099-01-01']);
        return (int)$this->pdo->lastInsertId();
    }

    private function pay(int $invoiceId): void
    {
        $this->pdo->prepare("UPDATE billing_invoices SET status = 'paid', paid_at = '2026-12-07 10:00:00' WHERE id = ?")->execute([$invoiceId]);
        Ledger::onInvoicePaid($this->pdo, $invoiceId);
    }

    public function testPctIsRequiredWhenCreatingPartner(): void
    {
        foreach ([null, '', 'abc', 0, 150] as $bad) {
            $erro = false;
            try { Partners::create($this->pdo, ['name' => 'Sorteamos', 'pct' => $bad]); } catch (\InvalidArgumentException $e) { $erro = true; }
            $this->assertTrue($erro, 'Deveria recusar % ' . var_export($bad, true));
        }
        $p = Partners::create($this->pdo, ['name' => 'Sorteamos', 'pct' => '12,5']);
        $this->assertEquals(12.5, $p['pct']);
        $this->assertEquals('agency_revenue', $p['base'], 'Base padrão: o que a upScale recebe');
        $type = $this->pdo->query('SELECT type FROM workspaces WHERE id = ' . $p['id'])->fetchColumn();
        $this->assertEquals('partner_whitelabel', $type);
        $this->assertEquals(1, (int)$this->pdo->query("SELECT COUNT(*) FROM audit_log WHERE entity = 'parceiros-partner'")->fetchColumn(), 'Criação vai para o histórico');
    }

    public function testCalculationByBaseAndPct(): void
    {
        $this->assertEquals(45.0, Ledger::compute(450, 10));
        $this->assertEquals(22.5, Ledger::compute(450, 10, 50));
        $c = $this->client('Cliente A');
        $agency = $this->partner('Sorteamos', 10, 'agency_revenue');
        $gmv = $this->partner('Indicador', 1, 'client_gmv');
        Partners::link($this->pdo, $agency, $c, 50, '2026-01-01');
        Partners::link($this->pdo, $gmv, $c, 50, '2026-01-01');
        $inv = $this->invoice($c, 4500, 450);
        Ledger::onInvoiceIssued($this->pdo, $inv);
        $a = Ledger::entries($this->pdo, $agency)[0];
        $g = Ledger::entries($this->pdo, $gmv)[0];
        $this->assertEquals('previsto', $a['status']);
        $this->assertEquals(22.5, $a['amount'], '450 × 10% × 50%');
        $this->assertEquals(22.5, $g['amount'], '4500 × 1% × 50%');
        $this->assertEquals(4500.0, $g['base_amount']);
    }

    public function testClientExceptionOverridesDefaultPct(): void
    {
        $c1 = $this->client('Cliente A');
        $c2 = $this->client('Cliente B');
        $p = $this->partner('Sorteamos', 10);
        Partners::link($this->pdo, $p, $c1, 100, '2026-01-01');
        Partners::link($this->pdo, $p, $c2, 100, '2026-01-01');
        Partners::setException($this->pdo, $p, $c2, '20');
        // A exceção vale a partir de hoje; a fatura precisa terminar depois disso.
        $end = Ledger::today();
        $i1 = $this->invoice($c1, 1000, 100, 'open', $end);
        $i2 = $this->invoice($c2, 1000, 100, 'open', $end);
        Ledger::sync($this->pdo, $p);
        $by = [];
        foreach (Ledger::entries($this->pdo, $p) as $e) $by[$e['invoice_id']] = $e['amount'];
        $this->assertEquals(10.0, $by[$i1]);
        $this->assertEquals(20.0, $by[$i2]);
        $clients = Partners::clients($this->pdo, $p);
        $this->assertTrue($clients[1]['exception'] || $clients[0]['exception'], 'Cliente com exceção aparece marcado');
    }

    public function testSplitBetweenPartnersCannotPass100(): void
    {
        $c = $this->client('Cliente A');
        $p1 = $this->partner('Sorteamos', 10);
        $p2 = $this->partner('Incrível', 10);
        Partners::link($this->pdo, $p1, $c, 60, '2026-01-01');
        $erro = false;
        try { Partners::link($this->pdo, $p2, $c, 50, '2026-01-01'); } catch (\DomainException $e) { $erro = true; $this->assertStringContains('40', $e->getMessage()); }
        $this->assertTrue($erro, 'Soma da divisão não passa de 100%');
        Partners::link($this->pdo, $p2, $c, 40, '2026-01-01');
        $inv = $this->invoice($c, 5000, 500);
        $this->pay($inv);
        $this->assertEquals(30.0, Ledger::entries($this->pdo, $p1)[0]['amount']);
        $this->assertEquals(20.0, Ledger::entries($this->pdo, $p2)[0]['amount']);
    }

    public function testPaidInvoiceBecomesAvailableAndIsIdempotent(): void
    {
        $c = $this->client('Cliente A');
        $p = $this->partner('Sorteamos', 10);
        Partners::link($this->pdo, $p, $c, 100, '2026-01-01');
        $inv = $this->invoice($c, 4500, 450);
        Ledger::onInvoiceIssued($this->pdo, $inv);
        Ledger::onInvoiceIssued($this->pdo, $inv);
        $this->assertEquals(45.0, Ledger::totals($this->pdo, $p)['previsto']);
        $this->assertEquals(0.0, Ledger::totals($this->pdo, $p)['disponivel'], 'Só entra no disponível o que o cliente pagou');
        $this->pay($inv);
        Ledger::onInvoicePaid($this->pdo, $inv);
        Ledger::sync($this->pdo);
        $t = Ledger::totals($this->pdo, $p);
        $this->assertEquals(0.0, $t['previsto']);
        $this->assertEquals(45.0, $t['disponivel']);
        $this->assertEquals(1, count(Ledger::entries($this->pdo, $p)), 'Sem lançamento duplicado');
    }

    public function testInvoiceBeforeLinkDateIsIgnored(): void
    {
        $c = $this->client('Cliente A');
        $p = $this->partner('Sorteamos', 10);
        Partners::link($this->pdo, $p, $c, 100, '2026-12-01');
        $old = $this->invoice($c, 1000, 100, 'paid', '2026-11-29');
        $new = $this->invoice($c, 1000, 100, 'paid', '2026-12-06');
        Ledger::sync($this->pdo, $p);
        $ids = array_column(Ledger::entries($this->pdo, $p), 'invoice_id');
        $this->assertEquals([$new], $ids);
    }

    public function testReversalAddsNegativeEntryToNextBatchAndKeepsHistory(): void
    {
        $c = $this->client('Cliente A');
        $p = $this->partner('Sorteamos', 10);
        Partners::link($this->pdo, $p, $c, 100, '2026-01-01');
        $i1 = $this->invoice($c, 4500, 450);
        $this->pay($i1);
        $lot = Payouts::build($this->pdo, $p);
        $this->assertEquals(45.0, $lot['total']);
        Payouts::markPaid($this->pdo, $lot['id'], '/uploads/w1_comprovante.png');
        Payouts::confirm($this->pdo, $p, $lot['id']);

        // Cliente teve o pagamento estornado depois do repasse.
        $this->pdo->exec("UPDATE billing_invoices SET status = 'cancelled' WHERE id = $i1");
        Ledger::sync($this->pdo, $p);
        Ledger::sync($this->pdo, $p);
        $entries = Ledger::entries($this->pdo, $p);
        $this->assertEquals(2, count($entries), 'Original + estorno, sem duplicar');
        $this->assertEquals('confirmado', $entries[1]['status'], 'O passado não muda');
        $this->assertEquals(45.0, $entries[1]['amount']);
        $this->assertEquals('estorno', $entries[0]['kind']);
        $this->assertEquals(-45.0, $entries[0]['amount']);

        // Só estorno: não monta lote negativo.
        $erro = false;
        try { Payouts::build($this->pdo, $p); } catch (\DomainException $e) { $erro = true; }
        $this->assertTrue($erro, 'Saldo negativo espera o próximo lote');

        // Próxima fatura paga: o estorno é descontado no lote.
        $i2 = $this->invoice($c, 10000, 1000, 'open', '2026-12-13');
        $this->pay($i2);
        $lot2 = Payouts::build($this->pdo, $p);
        $this->assertEquals(55.0, $lot2['total'], '100 − 45');
        $this->assertEquals(2, $lot2['items_count']);
    }

    public function testPreviewOnlyInvoiceCancelledIsMarkedCancelled(): void
    {
        $c = $this->client('Cliente A');
        $p = $this->partner('Sorteamos', 10);
        Partners::link($this->pdo, $p, $c, 100, '2026-01-01');
        $inv = $this->invoice($c, 1000, 100);
        Ledger::onInvoiceIssued($this->pdo, $inv);
        Ledger::onInvoiceReversed($this->pdo, $inv);
        $e = Ledger::entries($this->pdo, $p);
        $this->assertEquals(1, count($e));
        $this->assertEquals('cancelado', $e[0]['status']);
        $this->assertEquals(0.0, Ledger::totals($this->pdo, $p)['previsto']);
    }

    public function testPayoutTransitions(): void
    {
        $c = $this->client('Cliente A');
        $p = $this->partner('Sorteamos', 10);
        Partners::link($this->pdo, $p, $c, 100, '2026-01-01');
        $this->pay($this->invoice($c, 1000, 100));
        $lot = Payouts::build($this->pdo, $p);
        $this->assertEquals('agendado', $lot['status']);

        $erro = false;
        try { Payouts::confirm($this->pdo, $p, $lot['id']); } catch (\DomainException $e) { $erro = true; }
        $this->assertTrue($erro, 'Não confirma lote que ainda não foi pago');

        $erro = false;
        try { Payouts::markPaid($this->pdo, $lot['id'], ''); } catch (\InvalidArgumentException $e) { $erro = true; }
        $this->assertTrue($erro, 'Pagar exige comprovante');
        $erro = false;
        try { Payouts::markPaid($this->pdo, $lot['id'], 'javascript:alert(1)'); } catch (\InvalidArgumentException $e) { $erro = true; }
        $this->assertTrue($erro, 'Comprovante só /uploads/ ou https');

        $lot = Payouts::markPaid($this->pdo, $lot['id'], 'https://exemplo.com/comprovante.png');
        $this->assertEquals('pago', $lot['status']);
        $this->assertEquals('pago', Ledger::entries($this->pdo, $p)[0]['status']);

        $erro = false;
        try { Payouts::contest($this->pdo, $p, $lot['id'], 'x'); } catch (\InvalidArgumentException $e) { $erro = true; }
        $this->assertTrue($erro, 'Contestação exige motivo');
        $lot = Payouts::contest($this->pdo, $p, $lot['id'], 'Valor chegou menor na conta');
        $this->assertEquals('contestado', $lot['status']);
        $this->assertEquals('contestado', Ledger::entries($this->pdo, $p)[0]['status']);

        $lot = Payouts::resolve($this->pdo, $lot['id'], 'repay', 'Diferença paga', '/uploads/w1_novo.png');
        $this->assertEquals('pago', $lot['status']);
        $lot = Payouts::confirm($this->pdo, $p, $lot['id']);
        $this->assertEquals('confirmado', $lot['status']);
        $this->assertEquals('confirmado', Ledger::entries($this->pdo, $p)[0]['status']);
        $this->assertGreaterThanOrEqual(5, (int)$this->pdo->query("SELECT COUNT(*) FROM audit_log WHERE entity = 'parceiros-payout'")->fetchColumn());
    }

    public function testCancelledBatchReturnsEntriesToAvailable(): void
    {
        $c = $this->client('Cliente A');
        $p = $this->partner('Sorteamos', 10);
        Partners::link($this->pdo, $p, $c, 100, '2026-01-01');
        $this->pay($this->invoice($c, 1000, 100));
        $lot = Payouts::build($this->pdo, $p);
        Payouts::resolve($this->pdo, $lot['id'], 'cancel', 'Montado por engano');
        $this->assertEquals(10.0, Payouts::pendingTotal($this->pdo, $p));
        $this->assertEquals('cancelado', Payouts::get($this->pdo, $lot['id'])['status']);
    }

    public function testPartnersAreIsolated(): void
    {
        $c1 = $this->client('Cliente A');
        $c2 = $this->client('Cliente B');
        $p1 = $this->partner('Sorteamos', 10);
        $p2 = $this->partner('Incrível', 10);
        Partners::link($this->pdo, $p1, $c1, 100, '2026-01-01');
        Partners::link($this->pdo, $p2, $c2, 100, '2026-01-01');
        $this->pay($this->invoice($c1, 1000, 100));
        $this->pay($this->invoice($c2, 2000, 200));
        $this->assertEquals([$c1], array_column(Partners::clients($this->pdo, $p1), 'workspace_id'));
        $this->assertEquals([$c1], array_values(array_unique(array_column(Ledger::entries($this->pdo, $p1), 'workspace_id'))));
        $lot2 = Payouts::build($this->pdo, $p2);
        Payouts::markPaid($this->pdo, $lot2['id'], '/uploads/w2_c.png');
        $erro = false;
        try { Payouts::confirm($this->pdo, $p1, $lot2['id']); } catch (\DomainException $e) { $erro = true; }
        $this->assertTrue($erro, 'Parceiro não confirma lote de outro parceiro');
        $erro = false;
        try { Payouts::contest($this->pdo, $p1, $lot2['id'], 'Não é meu mas quero contestar'); } catch (\DomainException $e) { $erro = true; }
        $this->assertTrue($erro, 'Nem contesta');
        $this->assertEquals(10.0, Partners::summary($this->pdo, $p1)['available']);
        $this->assertEquals([], Partners::summary($this->pdo, $p1)['awaiting_confirmation']);
    }

    public function testPayoutScheduleAndCsv(): void
    {
        $prof = ['payout_cycle' => 'weekly', 'payout_weekday' => 5];
        $this->assertEquals('2026-12-11', Payouts::nextDate($prof, '2026-12-09'), 'Próxima sexta');
        $this->assertTrue(Payouts::isDue($prof, '2026-12-11'));
        $this->assertFalse(Payouts::isDue(['payout_cycle' => 'monthly', 'payout_weekday' => 5], '2026-12-11'), 'Mensal só na 1ª semana');
        $csv = Ledger::csv([['created_at' => '2026-12-07 10:00:00', 'client_name' => '=HYPERLINK("x")', 'invoice_id' => 7, 'period_start' => '2026-11-30', 'period_end' => '2026-12-06',
            'kind' => 'comissao', 'base' => 'agency_revenue', 'base_amount' => 450, 'pct' => 10, 'share_pct' => 100, 'amount' => 45, 'status' => 'disponivel', 'payout_id' => null]]);
        $this->assertStringContains('"Disponível"', $csv);
        $this->assertStringContains(';45,00;', $csv);
        $this->assertStringContains("\"'=HYPERLINK", $csv, 'Bloqueia fórmula no Excel');
    }

    public function testChangingPctKeepsHistory(): void
    {
        $p = $this->partner('Sorteamos', 10);
        Partners::update($this->pdo, $p, ['pct' => '15']);
        $this->assertEquals(15.0, Partners::get($this->pdo, $p)['pct']);
        $old = Ledger::ruleFor($this->pdo, $p, 0, '2026-06-01');
        $this->assertEquals(10.0, $old['pct'], 'Faturas antigas continuam com a % da época');
    }
}
