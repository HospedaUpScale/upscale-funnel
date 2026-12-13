<?php

namespace Tests\Unit;

use App\Alerts\AlertStore;
use App\Alerts\Engine;
use App\Alerts\Notifier;
use App\Alerts\Rules\AcceptanceBelowPortfolioRule;
use PDO;
use Tests\TestCase;

/** Frente 5 (Alertas): motor, regras e ações do painel, em SQLite na memória. */
class AlertsEngineTest extends TestCase
{
    private PDO $pdo;
    private string $mig;

    protected function setUp(): void
    {
        $this->mig = dirname(__DIR__, 2) . '/migrations';
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        // Só a base estável (até 0043) + a migration desta frente: as das outras frentes podem estar pela metade.
        foreach (glob($this->mig . '/*.sqlite.sql') as $f) {
            $n = (int)substr(basename($f), 0, 4);
            if ($n <= 43 || $n === 47) $this->pdo->exec(file_get_contents($f));
        }
    }

    private function applyMigration(string $prefix): void
    {
        foreach (glob($this->mig . '/' . $prefix . '_*.sqlite.sql') as $f) $this->pdo->exec(file_get_contents($f));
    }

    private function ws(string $name, int $createdDaysAgo = 60): int
    {
        $slug = strtolower(preg_replace('/\W+/', '-', $name)) . rand(1, 99999);
        $this->pdo->prepare("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status, created_at) VALUES ('merchant', ?, ?, ?, ?, 'active', ?)")
            ->execute([$name, $slug, hash('sha256', $slug . 'a'), hash('sha256', $slug . 'b'), gmdate('Y-m-d H:i:s', time() - $createdDaysAgo * 86400)]);
        return (int)$this->pdo->lastInsertId();
    }

    private function alerts(string $rule): array
    {
        $st = $this->pdo->prepare('SELECT * FROM alerts WHERE rule_key = ? ORDER BY id');
        $st->execute([$rule]);
        return $st->fetchAll();
    }

    private function engine(array $config = [], ?Notifier $n = null, ?callable $http = null): Engine
    {
        return new Engine($this->pdo, $config, $n ?? new Notifier([], fn() => true), $http ?? fn() => 200);
    }

    public function testSeedsRulesAndTurnsOffRulesWhoseTableIsMissing(): void
    {
        $sum = $this->engine()->run();
        $this->assertEquals(9, (int)$this->pdo->query('SELECT COUNT(*) FROM alert_rules')->fetchColumn());
        $this->assertEquals('sem_dados', $sum['rules']['sem_contato']['status'], 'Sem client_notes (frente 3) a regra se desliga sozinha');
        $this->assertStringContains('client_notes', $sum['rules']['sem_contato']['message']);
        foreach (['pix_falhando', 'webhook_parado', 'pagina_fora', 'fatura_vencida', 'pix_teste_ligado', 'queda_faturamento', 'aceite_baixo'] as $k) {
            $this->assertEquals('ok', $sum['rules'][$k]['status'], "Regra $k deveria rodar: " . $sum['rules'][$k]['message']);
        }
        $this->assertEquals(0, $sum['opened']);
    }

    public function testInvoiceOverdueOpensCountsAndResolvesByItself(): void
    {
        $ws = $this->ws('Garagem do Sonho');
        $due = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->modify('-5 days')->format('Y-m-d');
        $this->pdo->prepare("INSERT INTO billing_invoices (workspace_id, period_start, period_end, amount, status, due_date) VALUES (?, '2026-11-01', '2026-11-07', 450, 'sent', ?)")->execute([$ws, $due]);
        $inv = (int)$this->pdo->lastInsertId();
        // Fatura vencida há só 1 dia não alerta.
        $recent = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->modify('-1 day')->format('Y-m-d');
        $this->pdo->prepare("INSERT INTO billing_invoices (workspace_id, period_start, period_end, amount, status, due_date) VALUES (?, '2026-11-08', '2026-11-14', 90, 'open', ?)")->execute([$ws, $recent]);

        $e = $this->engine();
        $e->run(null, ['fatura_vencida']);
        $a = $this->alerts('fatura_vencida');
        $this->assertEquals(1, count($a));
        $this->assertEquals('aberto', $a[0]['status']);
        $this->assertEquals('atencao', $a[0]['severity']);
        $this->assertEquals('/hub/v2/financeiro.html?fatura=' . $inv, $a[0]['action_url']);
        $this->assertStringContains('R$ 450,00', $a[0]['detail']);

        $e->run(null, ['fatura_vencida']);
        $a = $this->alerts('fatura_vencida');
        $this->assertEquals(1, count($a), 'Mesma condição não duplica o alerta');
        $this->assertEquals(2, (int)$a[0]['occurrences']);

        $this->pdo->prepare("UPDATE billing_invoices SET status = 'paid' WHERE id = ?")->execute([$inv]);
        $sum = $e->run(null, ['fatura_vencida']);
        $a = $this->alerts('fatura_vencida');
        $this->assertEquals(1, $sum['resolved']);
        $this->assertEquals('resolvido', $a[0]['status']);
        $this->assertEquals(Engine::SYSTEM, $a[0]['resolved_by']);
    }

    public function testRaffleQuotasNotConfirmedAlertsTheTeamOnTheFirstFailure(): void
    {
        $this->applyMigration('0061');
        $ws = $this->ws('Rifa fora do ar');
        $ok = $this->ws('Rifa em dia');
        $ins = $this->pdo->prepare("INSERT INTO postback_outbox (workspace_id, order_id, status, attempts, next_attempt_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $now = gmdate('Y-m-d H:i:s');
        $ins->execute([$ws, 1, 'pending', 1, $now, $now, $now]);    // primeira falha
        $ins->execute([$ws, 2, 'gave_up', 40, $now, $now, $now]);   // passou dos 3 dias
        $ins->execute([$ok, 3, 'delivered', 1, $now, $now, $now]);
        $ins->execute([$ok, 4, 'pending', 0, $now, $now, $now]);    // ainda nem tentou: não é falha
        $sent = [];
        $n = new Notifier(['alerts' => ['alerts_webhook_url' => 'https://time.example/hook']], function ($url, $body) use (&$sent) { $sent[] = $body; return true; });
        $this->engine([], $n)->run(null, ['cotas_sem_confirmacao_rifa']);
        $a = $this->alerts('cotas_sem_confirmacao_rifa');
        $this->assertEquals(1, count($a), 'Só o cliente com falha.');
        $this->assertEquals($ws, (int)$a[0]['workspace_id']);
        $this->assertEquals('critico', $a[0]['severity']);
        $this->assertStringContains('2 pedidos', $a[0]['detail']);
        $this->assertStringContains('Reenviar cotas à rifa', $a[0]['detail']);
        $this->assertEquals(1, count($sent), 'Crítico vai para o canal do time.');
        // A rifa confirmou tudo: o alerta resolve sozinho.
        $this->pdo->exec("UPDATE postback_outbox SET status = 'delivered'");
        $this->engine([], $n)->run(null, ['cotas_sem_confirmacao_rifa']);
        $this->assertEquals('resolvido', $this->alerts('cotas_sem_confirmacao_rifa')[0]['status']);
    }

    public function testPixTestModeOnForTooLong(): void
    {
        $old = $this->ws('Ligado faz tempo');
        $new = $this->ws('Ligado agora');
        // PixTestMode::enable grava "agora + 24 h" com date(): ligado há 2 h e há 10 min.
        $this->pdo->prepare('UPDATE workspaces SET pix_test_until = ?, pix_test_auto_seconds = 5 WHERE id = ?')->execute([date('Y-m-d H:i:s', time() + 22 * 3600), $old]);
        $this->pdo->prepare('UPDATE workspaces SET pix_test_until = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() + 24 * 3600 - 600), $new]);
        $this->engine()->run(null, ['pix_teste_ligado']);
        $a = $this->alerts('pix_teste_ligado');
        $this->assertEquals(1, count($a));
        $this->assertEquals($old, (int)$a[0]['workspace_id']);
        $this->assertStringContains('Confirmação automática em 5 s', $a[0]['detail']);
    }

    public function testPixFailingUsesErrorCenterAndNotifiesCriticalOnce(): void
    {
        $this->applyMigration('0048');
        $ws = $this->ws('Sincero');
        $now = gmdate('Y-m-d H:i:s', time() - 120);
        $ev = $this->pdo->prepare("INSERT INTO conversion_events (workspace_id, event_name, created_at) VALUES (?, 'pix_generated', ?)");
        for ($i = 0; $i < 30; $i++) $ev->execute([$ws, $now]);
        $er = $this->pdo->prepare("INSERT INTO error_events (workspace_id, session_id, kind, event, created_at) VALUES (?, ?, 'error', ?, ?)");
        $er->execute([$ws, 's1', 'server_pix', $now]);
        $er->execute([$ws, 's1', 'server_pix', $now]);  // mesmo comprador tocando de novo: conta 1
        $er->execute([$ws, 's2', 'pix_timeout', $now]);
        $er->execute([$ws, 's3', 'video_error', $now]); // não é falha de Pix

        $calls = [];
        $n = new Notifier(['alerts' => ['alerts_webhook_url' => 'https://exemplo.test/hook']], function ($url, $body, $headers) use (&$calls) { $calls[] = json_decode($body, true); return true; });
        $e = $this->engine([], $n);
        $sum = $e->run(null, ['pix_falhando']);
        $a = $this->alerts('pix_falhando');
        $this->assertEquals(1, count($a), '2 de 32 tentativas = 6,3% > 2%');
        $this->assertEquals('critico', $a[0]['severity']);
        $this->assertStringContains('2 de 32 tentativas', $a[0]['detail']);
        $this->assertEquals('/hub/v2/erros.html?ws=' . $ws, $a[0]['action_url']);
        $this->assertEquals(1, $sum['notified']);
        $this->assertEquals('critico', $calls[0]['severity']);
        $this->assertEquals('Sincero', $calls[0]['client']);
        $this->assertTrue($a[0]['notified_at'] !== null);

        $e->run(null, ['pix_falhando']);
        $this->assertEquals(1, count($calls), 'Não avisa de novo enquanto o alerta continua aberto');

        // Janela de 15 min passou: as falhas saem da conta e o alerta resolve sozinho.
        $e->run(Engine::now()->modify('+30 minutes'), ['pix_falhando']);
        $this->assertEquals('resolvido', $this->alerts('pix_falhando')[0]['status']);
    }

    public function testRaffleWebhookStoppedOnlyAtUsualSellingHours(): void
    {
        $usual = $this->ws('Vende todo dia neste horário');
        $other = $this->ws('Vende em outro horário');
        $ins = $this->pdo->prepare('INSERT INTO order_access_tokens (token, workspace_id, external_order_id, expires_at, created_at) VALUES (?, ?, ?, ?, ?)');
        $t = time();
        for ($d = 1; $d <= 7; $d++) {
            $ins->execute(['u' . $d, $usual, 'u' . $d, gmdate('Y-m-d H:i:s', $t + 3600), gmdate('Y-m-d H:i:s', $t - $d * 86400 - 1800)]);
            $ins->execute(['o' . $d, $other, 'o' . $d, gmdate('Y-m-d H:i:s', $t + 3600), gmdate('Y-m-d H:i:s', $t - $d * 86400 - 8 * 3600)]);
        }
        // Última venda dos dois: 3 h atrás.
        $ins->execute(['u0', $usual, 'u0', gmdate('Y-m-d H:i:s', $t + 3600), gmdate('Y-m-d H:i:s', $t - 3 * 3600)]);
        $ins->execute(['o0', $other, 'o0', gmdate('Y-m-d H:i:s', $t + 3600), gmdate('Y-m-d H:i:s', $t - 3 * 3600)]);

        $this->engine()->run(null, ['webhook_parado']);
        $a = $this->alerts('webhook_parado');
        $this->assertEquals(1, count($a));
        $this->assertEquals($usual, (int)$a[0]['workspace_id']);
        $this->assertEquals('critico', $a[0]['severity']);
        $this->assertStringContains('7 dos últimos 14 dias', $a[0]['detail']);
    }

    public function testPageDownNeedsConsecutiveFailuresAndResolvesWhenBack(): void
    {
        $ws = $this->ws('Página');
        $ins = $this->pdo->prepare("INSERT INTO upsell_offers (workspace_id, title, slug, is_published, is_active) VALUES (?, ?, ?, 1, 1)");
        $ins->execute([$ws, 'Oferta quebrada', 'quebrada']);
        $bad = (int)$this->pdo->lastInsertId();
        $ins->execute([$ws, 'Oferta boa', 'boa']);
        $ins = $this->pdo->prepare("INSERT INTO upsell_offers (workspace_id, title, slug, is_published, is_active) VALUES (?, 'Rascunho', 'rascunho', 0, 1)");
        $ins->execute([$ws]);

        $up = false;
        $seen = [];
        $http = function (string $url, int $timeout) use (&$up, &$seen) {
            $seen[] = $url;
            return (!$up && str_ends_with($url, '/o/quebrada')) ? 502 : 200;
        };
        $e = $this->engine(['alerts' => ['base_url' => 'https://painel.test']], null, $http);
        $e->run(null, ['pagina_fora']);
        $this->assertEquals(0, count($this->alerts('pagina_fora')), 'Uma falha só não alerta');
        $this->assertEquals(2, count($seen), 'Rascunho não é checado');
        $this->assertTrue(in_array('https://painel.test/o/quebrada', $seen, true));

        $e->run(null, ['pagina_fora']);
        $a = $this->alerts('pagina_fora');
        $this->assertEquals(1, count($a));
        $this->assertEquals('pagina_fora:' . $ws . ':offer' . $bad, $a[0]['dedupe_key']);
        $this->assertEquals('/hub/v2/estudio.html?ws=' . $ws, $a[0]['action_url']);
        $this->assertStringContains('erro 502', $a[0]['detail']);

        $up = true;
        $e->run(null, ['pagina_fora']);
        $this->assertEquals('resolvido', $this->alerts('pagina_fora')[0]['status']);
    }

    public function testPageCheckRotatesAndOnlyResolvesWhatWasChecked(): void
    {
        $ws = $this->ws('Muitas páginas');
        $ins = $this->pdo->prepare("INSERT INTO upsell_offers (workspace_id, title, slug, is_published, is_active) VALUES (?, ?, ?, 1, 1)");
        foreach (['a', 'b', 'c'] as $s) $ins->execute([$ws, "Oferta $s", $s]);
        $seen = [];
        $e = $this->engine([], null, function ($url) use (&$seen) { $seen[] = basename($url); return 200; });
        $e->saveRule('pagina_fora', ['params' => ['max_por_rodada' => 2]], 'teste');
        $e->run(null, ['pagina_fora']);
        $e->run(null, ['pagina_fora']);
        $this->assertEquals(['a', 'b', 'c', 'a'], $seen, 'Rodízio: 2 por rodada, continuando de onde parou');
    }

    public function testManualResolveIsNotReopenedDuringSilenceAndRuleCanBeTurnedOff(): void
    {
        $ws = $this->ws('Cliente');
        $due = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->modify('-10 days')->format('Y-m-d');
        $this->pdo->prepare("INSERT INTO billing_invoices (workspace_id, period_start, period_end, amount, status, due_date) VALUES (?, '2026-11-01', '2026-11-07', 100, 'open', ?)")->execute([$ws, $due]);
        $e = $this->engine();
        $e->run(null, ['fatura_vencida']);
        $store = new AlertStore($this->pdo);
        $id = (int)$this->alerts('fatura_vencida')[0]['id'];

        $this->assertFalse($store->resolve($id, 'Outro cliente', [999]), 'Fora do escopo não resolve');
        $this->assertTrue($store->resolve($id, 'Lucas', null));
        $e->run(null, ['fatura_vencida']);
        $this->assertEquals(1, count($this->alerts('fatura_vencida')), 'Resolvido à mão não reabre no silêncio');
        $e->run(Engine::now()->modify('+7 hours'), ['fatura_vencida']);
        $a = $this->alerts('fatura_vencida');
        $this->assertEquals(2, count($a), 'Passado o silêncio, a condição que continua reabre');
        $this->assertEquals('aberto', $a[1]['status']);

        $rule = $e->saveRule('fatura_vencida', ['is_active' => false, 'params' => ['dias' => '-4']], 'Lucas');
        $this->assertFalse($rule['is_active']);
        $this->assertEquals(0, $rule['params']['dias'], 'Número abaixo do mínimo vira o mínimo');
        $this->assertEquals('resolvido', $this->alerts('fatura_vencida')[1]['status'], 'Desligar a regra resolve os alertas dela');
        $sum = $e->run(null, ['fatura_vencida']);
        $this->assertEquals('desligada', $sum['rules']['fatura_vencida']['status']);
        $this->assertEquals(2, count($this->alerts('fatura_vencida')));

        $erro = false;
        try { $e->saveRule('fatura_vencida', ['severity' => 'altissima'], 'Lucas'); } catch (\InvalidArgumentException $x) { $erro = true; }
        $this->assertTrue($erro, 'Gravidade inválida é recusada');
    }

    public function testNoContactTurnsOnWhenCrmTablesExist(): void
    {
        $this->applyMigration('0046');
        $quiet = $this->ws('Esquecido', 40);
        $talked = $this->ws('Acompanhado', 40);
        $this->ws('Novo', 3);
        $this->pdo->prepare('INSERT INTO client_notes (workspace_id, body, created_at) VALUES (?, ?, ?)')->execute([$quiet, 'Reunião', gmdate('Y-m-d H:i:s', time() - 20 * 86400)]);
        $this->pdo->prepare('INSERT INTO client_tasks (workspace_id, title, created_at) VALUES (?, ?, ?)')->execute([$talked, 'Ligar', gmdate('Y-m-d H:i:s', time() - 2 * 86400)]);

        $e = $this->engine();
        $sum = $e->run(null, ['sem_contato']);
        $this->assertEquals('ok', $sum['rules']['sem_contato']['status']);
        $a = $this->alerts('sem_contato');
        $this->assertEquals(1, count($a), 'Só o cliente antigo sem nota/tarefa recente');
        $this->assertEquals($quiet, (int)$a[0]['workspace_id']);
        $this->assertEquals('aviso', $a[0]['severity']);
        $this->assertStringContains('20 dias', $a[0]['detail']);

        $this->pdo->prepare('INSERT INTO client_notes (workspace_id, body) VALUES (?, ?)')->execute([$quiet, 'Falei hoje']);
        $e->run(null, ['sem_contato']);
        $this->assertEquals('resolvido', $this->alerts('sem_contato')[0]['status']);
    }

    public function testRevenueDropAndAcceptanceBelowPortfolio(): void
    {
        $drop = $this->ws('Caiu');
        $steady = $this->ws('Firme');
        $o = $this->pdo->prepare("INSERT INTO orders (workspace_id, status, upsell_amount, total_amount, paid_at, created_at) VALUES (?, 'paid', ?, ?, ?, ?)");
        $at = fn(int $d) => gmdate('Y-m-d H:i:s', time() - $d * 86400);
        $o->execute([$drop, 1000, 1000, $at(10), $at(10)]);
        $o->execute([$drop, 200, 200, $at(3), $at(3)]);
        $o->execute([$steady, 500, 500, $at(10), $at(10)]);
        $o->execute([$steady, 480, 480, $at(3), $at(3)]);
        $this->engine()->run(null, ['queda_faturamento']);
        $a = $this->alerts('queda_faturamento');
        $this->assertEquals(1, count($a));
        $this->assertEquals($drop, (int)$a[0]['workspace_id']);
        $this->assertStringContains('caiu 80%', $a[0]['detail']);

        // Aceite: 4 clientes, 20 vendas da rifa por dia; 3 aceitam ~25%, um aceita 5%.
        $low = $this->ws('Aceite baixo');
        $peers = [$this->ws('P1'), $this->ws('P2'), $this->ws('P3')];
        $tok = $this->pdo->prepare('INSERT INTO order_access_tokens (token, workspace_id, external_order_id, expires_at, created_at) VALUES (?, ?, ?, ?, ?)');
        $noon = (new \DateTimeImmutable('today 12:00', new \DateTimeZone('America/Sao_Paulo')))->setTimezone(new \DateTimeZone('UTC'));
        $k = 0;
        for ($d = 1; $d <= 3; $d++) {
            $when = $noon->modify("-$d days")->format('Y-m-d H:i:s');
            foreach (array_merge([$low], $peers) as $ws) {
                for ($i = 0; $i < 20; $i++) { $k++; $tok->execute(['t' . $k, $ws, 'p' . $k, $when, $when]); }
                $buys = $ws === $low ? 1 : 5;
                for ($i = 0; $i < $buys; $i++) $o->execute([$ws, 10, 10, $when, $when]);
            }
        }
        $this->engine()->run(null, ['aceite_baixo']);
        $a = $this->alerts('aceite_baixo');
        $this->assertEquals(1, count($a));
        $this->assertEquals($low, (int)$a[0]['workspace_id']);
        $this->assertStringContains('5%', $a[0]['detail']);
        $this->assertEquals(2.5, AcceptanceBelowPortfolioRule::median([1, 4, 2, 3]));
    }

    public function testStoreListsByScopeAndMarksSeen(): void
    {
        $a = $this->ws('A');
        $b = $this->ws('B');
        $due = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->modify('-9 days')->format('Y-m-d');
        $ins = $this->pdo->prepare("INSERT INTO billing_invoices (workspace_id, period_start, period_end, amount, status, due_date) VALUES (?, '2026-11-01', '2026-11-07', 10, 'open', ?)");
        $ins->execute([$a, $due]);
        $ins->execute([$b, $due]);
        $this->pdo->prepare('UPDATE workspaces SET pix_test_until = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() + 3600), $a]);
        $this->engine()->run(null, ['fatura_vencida', 'pix_teste_ligado']);

        $s = new AlertStore($this->pdo);
        $this->assertEquals(3, count($s->list([], null)));
        $mine = $s->list([], [$b]);
        $this->assertEquals(1, count($mine), 'Escopo limita aos clientes visíveis');
        $this->assertEquals('B', $mine[0]['workspace_name']);
        $this->assertEquals(0, count($s->list([], [])));
        $this->assertEquals(2, count($s->list(['workspace_id' => $a], null)));

        $c = $s->counts(null);
        $this->assertEquals(3, $c['atencao']);
        $this->assertEquals(3, $c['novos']);
        $this->assertEquals(0, $s->badge(null), 'Badge conta só críticos');

        $ids = array_map(fn($x) => $x['id'], $s->list([], null));
        $this->assertEquals(1, $s->markSeen($ids, 'Lucas', [$b]), 'Só marca o que está no escopo');
        $this->assertEquals(2, $s->markSeen($ids, 'Lucas', null));
        $this->assertEquals(0, $s->counts(null)['novos']);
        $this->assertEquals(3, $s->counts(null)['abertos'], 'Visto continua na lista de abertos');
        $this->assertTrue(str_ends_with((string)$s->list([], null)[0]['last_seen_at'], 'Z'), 'Datas em ISO UTC');
    }
}
