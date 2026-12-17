<?php

namespace Tests\Unit;

use App\Crm\ClientDirectory;
use App\Crm\ClientList;
use App\Crm\ClientNoteRepository;
use App\Crm\ClientProfileRepository;
use App\Crm\ClientStats;
use App\Crm\ClientTaskRepository;
use App\Crm\HealthScore;
use App\Crm\Timeline;
use PDO;
use Tests\TestCase;

/** Frente 3 (CRM): saúde do cliente, regras da lista e repositórios em SQLite em memória. */
class CrmTest extends TestCase
{
    private function db(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec("CREATE TABLE workspaces (id INTEGER PRIMARY KEY, parent_id INTEGER NULL, type TEXT NOT NULL DEFAULT 'merchant', name TEXT NOT NULL,
            slug TEXT NOT NULL, custom_domain TEXT NULL, status TEXT NOT NULL DEFAULT 'active', created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT)');
        $pdo->exec('CREATE TABLE workspace_memberships (id INTEGER PRIMARY KEY, workspace_id INTEGER, user_id INTEGER, role TEXT)');
        $pdo->exec("CREATE TABLE orders (id INTEGER PRIMARY KEY, workspace_id INTEGER, customer_id INTEGER NULL, offer_id INTEGER NULL, status TEXT,
            upsell_amount REAL DEFAULT 0, total_amount REAL DEFAULT 0, paid_at TEXT NULL, created_at TEXT)");
        $pdo->exec('CREATE TABLE conversion_events (id INTEGER PRIMARY KEY, workspace_id INTEGER, order_id INTEGER NULL, event_name TEXT, metadata TEXT NULL, offer_id INTEGER NULL, campaign_id INTEGER NULL, funnel_id INTEGER NULL, created_at TEXT)');
        $pdo->exec('CREATE TABLE order_access_tokens (id INTEGER PRIMARY KEY, workspace_id INTEGER, is_paid INTEGER DEFAULT 1, upsell_converted INTEGER DEFAULT 0, created_at TEXT)');
        $pdo->exec('CREATE TABLE custom_domains (id INTEGER PRIMARY KEY, workspace_id INTEGER, domain TEXT, status TEXT, is_primary INTEGER DEFAULT 0)');
        $pdo->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, created_at TEXT, updated_at TEXT, repeat_count INTEGER DEFAULT 1, actor_name TEXT, actor_email TEXT,
            workspace_id INTEGER, entity TEXT, action TEXT, entity_id TEXT, entity_label TEXT, summary TEXT)');
        $pdo->exec(file_get_contents(__DIR__ . '/../../migrations/0046_crm_clientes.sqlite.sql'));
        $pdo->exec("INSERT INTO workspaces (id, type, name, slug) VALUES (1, 'super_admin', 'Agência', 'adm'), (2, 'merchant', 'Rifa do Zé', 'ze'),
            (3, 'merchant', 'Ágata Prêmios', 'agata'), (4, 'partner_whitelabel', 'Parceiro X', 'px')");
        $pdo->exec("INSERT INTO users (id, name, email) VALUES (10, 'Ana Gestora', 'ana@x.com'), (11, 'Bruno', 'bruno@x.com')");
        $pdo->exec("INSERT INTO workspace_memberships (workspace_id, user_id, role) VALUES (1, 10, 'super_admin')");
        return $pdo;
    }

    /** Agora fixo: 09/12/2026 15:00 em Brasília (18:00 UTC). */
    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-09 15:00:00', new \DateTimeZone('America/Sao_Paulo'));
    }

    public function testHealthScoreFormulaAndWeights(): void
    {
        // Igual à média, metade dos Pix pagos, sem alertas, contato ontem.
        $h = HealthScore::compute(['sales_7d' => 1000, 'sales_prev_weekly_avg' => 1000, 'pix_generated_7d' => 100, 'pix_paid_7d' => 50,
            'alerts_available' => true, 'alerts_open' => 0, 'days_since_contact' => 1]);
        $this->assertEquals(['sales' => 88, 'pix' => 100, 'alerts' => 100, 'contact' => 100], $h['parts']);
        $this->assertEquals(95, $h['score'], '0,4×88 + 0,3×100 + 0,2×100 + 0,1×100 = 95,2');
        $this->assertEquals('ok', $h['level']);

        // Vendas despencaram, poucos Pix pagos, alerta crítico, nunca contatado → crítico.
        $bad = HealthScore::compute(['sales_7d' => 100, 'sales_prev_weekly_avg' => 1000, 'pix_generated_7d' => 100, 'pix_paid_7d' => 5,
            'alerts_available' => true, 'alerts_open' => 2, 'alerts_critical' => 1, 'days_since_contact' => null]);
        $this->assertEquals(0, $bad['parts']['sales']);
        $this->assertEquals(10, $bad['parts']['pix'], '5% pagos ÷ 50% = 0,1');
        $this->assertEquals(65, $bad['parts']['alerts'], '100 − 25 (crítico) − 10 (outro)');
        $this->assertEquals('bad', $bad['level']);
        $this->assertEquals('Crítico', $bad['label']);
    }

    public function testHealthScoreRedistributesMissingParts(): void
    {
        // Sem tabela de alertas e sem Pix gerado: sobram vendas (40) e contato (10) → pesos 80% e 20%.
        $h = HealthScore::compute(['sales_7d' => 500, 'sales_prev_weekly_avg' => 0, 'alerts_available' => false, 'days_since_contact' => 20]);
        $this->assertEquals(null, $h['parts']['alerts']);
        $this->assertEquals(null, $h['parts']['pix']);
        $this->assertEquals(80.0, $h['weights']['sales']);
        $this->assertEquals(20.0, $h['weights']['contact']);
        $this->assertEquals(80, $h['score'], 'Cliente novo vendendo (100) com contato atrasado (0)');
        $this->assertEquals(50, HealthScore::salesPart(0, 0), 'Sem histórico e sem venda = neutro');
        $this->assertEquals(50, HealthScore::contactPart(8.5));
        $this->assertEquals(-50.0, HealthScore::deltaPct(500, 1000));
        $this->assertEquals(null, HealthScore::deltaPct(500, 0));
    }

    public function testListFiltersCountsSortAndPagination(): void
    {
        $mk = fn($id, $name, $score, $delta, $days, $mgr = null, $stage = 'ativo') => [
            'id' => $id, 'name' => $name, 'domain' => null, 'contact_name' => null, 'raffle_platform' => null,
            'manager' => $mgr ? ['id' => $mgr, 'name' => 'G' . $mgr] : null, 'stage' => $stage, 'sales_7d' => (float)$id,
            'delta_pct' => $delta, 'pix_paid_7d' => 0, 'days_since_contact' => $days,
            'health' => ['score' => $score, 'level' => HealthScore::level($score), 'label' => HealthScore::label($score)],
        ];
        $rows = [$mk(1, 'Zeta', 20, -50.0, 1, 10), $mk(2, 'Alfa', 90, 35.0, 10), $mk(3, 'Ômega', 60, null, null, 10, 'onboarding'), $mk(4, 'Beta', 35, 0.0, 2)];

        $r = ClientList::query($rows, ['filter' => 'all']);
        $this->assertEquals(['all' => 4, 'critical' => 2, 'falling' => 1, 'growing' => 1, 'no_contact' => 2], $r['counts']['filters']);
        $this->assertEquals([1, 4, 3, 2], array_column($r['items'], 'id'), 'Padrão: pior saúde primeiro');
        $this->assertEquals(['10' => 2, 'none' => 2], $r['counts']['managers']);
        $this->assertEquals(1, $r['counts']['stages']['onboarding']);

        $r = ClientList::query($rows, ['filter' => 'critical', 'manager' => '10']);
        $this->assertEquals([1], array_column($r['items'], 'id'));
        $this->assertEquals(1, $r['counts']['filters']['critical'], 'Contagem respeita o gestor escolhido');

        $r = ClientList::query($rows, ['q' => 'omega']);
        $this->assertEquals([3], array_column($r['items'], 'id'), 'Busca ignora acento e maiúscula');

        $r = ClientList::query($rows, ['sort' => 'name', 'per' => 2, 'page' => 2]);
        $this->assertEquals(['Ômega', 'Zeta'], array_column($r['items'], 'name'), 'Alfa, Beta | Ômega, Zeta (acento não atrapalha)');
        $this->assertEquals(2, $r['pages']);

        $r = ClientList::query($rows, ['sort' => 'contact']);
        $this->assertEquals(3, $r['items'][0]['id'], 'Nunca contatado aparece primeiro');
    }

    public function testProfilesAreCreatedOnDemandAndUpdated(): void
    {
        $pdo = $this->db();
        $repo = new ClientProfileRepository($pdo);
        $this->assertEquals(0, (int)$pdo->query('SELECT COUNT(*) FROM client_profiles')->fetchColumn());
        $many = $repo->many([2, 3]);
        $this->assertEquals('onboarding', $many[2]['stage']);
        $this->assertEquals(2, (int)$pdo->query('SELECT COUNT(*) FROM client_profiles')->fetchColumn());
        $repo->ensureMany([2, 3]);
        $this->assertEquals(2, (int)$pdo->query('SELECT COUNT(*) FROM client_profiles')->fetchColumn(), 'Não duplica');

        $repo->setStage(2, 'em_risco');
        $repo->setManager(2, 10);
        $repo->touchContact(2, '2026-12-08 12:00:00');
        $repo->updateInfo(2, ['raffle_platform' => 'Incrível Tech', 'contact_whatsapp' => '(11) 98765-4321']);
        $p = $repo->get(2);
        $this->assertEquals('em_risco', $p['stage']);
        $this->assertEquals(10, $p['manager_user_id']);
        $this->assertEquals('11987654321', $p['contact_whatsapp']);
        $this->assertEquals('Incrível Tech', $p['raffle_platform']);
        $erro = false;
        try { $repo->setStage(2, 'perdido'); } catch (\InvalidArgumentException $e) { $erro = true; }
        $this->assertTrue($erro, 'Estágio fora da lista é recusado');
    }

    public function testNotesAndTasks(): void
    {
        $pdo = $this->db();
        $notes = new ClientNoteRepository($pdo);
        $tasks = new ClientTaskRepository($pdo);
        $n = $notes->add(2, '  Ligou pedindo nova página ', 'contact', 10, 'Ana Gestora');
        $this->assertEquals('Ligou pedindo nova página', $n['body']);
        $this->assertEquals('contact', $n['kind']);
        $erro = false;
        try { $notes->add(2, '   '); } catch (\InvalidArgumentException $e) { $erro = true; }
        $this->assertTrue($erro, 'Nota vazia é recusada');

        $a = $tasks->create(2, 'Sem prazo');
        $b = $tasks->create(2, 'Prazo cedo', 10, '2026-12-10', 10, 'Ana');
        $tasks->create(3, 'Outro cliente', null, '2026-12-01');
        $this->assertEquals('Prazo cedo', $tasks->nextOpen([2, 3])[2]['title'], 'Próximo passo = prazo mais próximo');
        $this->assertTrue($tasks->setDone($b['id'], 3, true) === null, 'Não conclui tarefa de outro cliente');
        $done = $tasks->setDone($b['id'], 2, true, 10);
        $this->assertTrue($done['done']);
        $this->assertEquals('Sem prazo', $tasks->nextOpen([2])[2]['title']);
        $list = $tasks->forWorkspace(2);
        $this->assertEquals([$a['id'], $b['id']], array_column($list, 'id'), 'Abertas antes das feitas');
        $erro = false;
        try { $tasks->create(2, 'x', null, '10/12/2026'); } catch (\InvalidArgumentException $e) { $erro = true; }
        $this->assertTrue($erro, 'Prazo precisa ser AAAA-MM-DD');
    }

    public function testStatsSalesVsAveragePixAndTestOrdersExcluded(): void
    {
        $pdo = $this->db();
        $ins = $pdo->prepare("INSERT INTO orders (id, workspace_id, customer_id, status, upsell_amount, paid_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
        // Semanas anteriores (dias 8 a 28): 3 vendas de R$ 100 → média semanal R$ 100.
        $ins->execute([1, 2, 1, 'paid', 100, '2026-11-20 15:00:00', '2026-11-20 15:00:00']);
        $ins->execute([2, 2, 1, 'paid', 100, '2026-11-25 15:00:00', '2026-11-25 15:00:00']);
        $ins->execute([3, 2, 1, 'paid', 100, '2026-11-30 15:00:00', '2026-11-30 15:00:00']);
        // Últimos 7 dias: R$ 50 hoje (Brasília) + 1 pendente + 1 paga por Pix de teste (fora).
        $ins->execute([4, 2, 5, 'paid', 50, '2026-12-09 13:00:00', '2026-12-09 12:59:00']);
        $ins->execute([5, 2, 6, 'pending', 30, null, '2026-12-08 10:00:00']);
        $ins->execute([6, 2, 7, 'paid', 999, '2026-12-08 10:00:00', '2026-12-08 10:00:00']);
        // 02:00 UTC do dia 09 ainda é dia 08 em Brasília.
        $ins->execute([7, 2, 5, 'paid', 20, '2026-12-09 02:00:00', '2026-12-09 01:00:00']);
        $pdo->exec("INSERT INTO conversion_events (workspace_id, order_id, event_name, metadata, created_at) VALUES (2, 6, 'pix_paid', '{\"source\":\"pix_test\"}', '2026-12-08 10:00:00')");

        $stats = new ClientStats($pdo, $this->now());
        $s = $stats->forWorkspaces([2, 3]);
        $this->assertEquals(50.0, $s[2]['sales_today']);
        $this->assertEquals(70.0, $s[2]['sales_7d']);
        $this->assertEquals(100.0, $s[2]['sales_prev_weekly_avg']);
        $this->assertEquals(-30.0, $s[2]['delta_pct']);
        $this->assertEquals(20.0, $s[2]['daily']['2026-12-08'], 'Venda das 02:00 UTC conta no dia anterior em Brasília');
        $this->assertEquals(3, $s[2]['pix_generated_7d'], 'Pix de teste fora');
        $this->assertEquals(2, $s[2]['pix_paid_7d']);
        $this->assertEquals(14, count($s[2]['spark']));
        $this->assertEquals(0.0, $s[3]['sales_7d'], 'Cliente sem venda aparece zerado');
        $this->assertFalse($s[2]['alerts_available'], 'Sem tabela de alertas');

        $f = $stats->funnelToday(2);
        $this->assertEquals('Pagaram', $f[2]['label']);
        $this->assertEquals(1, $f[2]['value']);
    }

    public function testDirectoryRowsAndDetailWithTimelineAndBanner(): void
    {
        $pdo = $this->db();
        $pdo->exec("INSERT INTO custom_domains (workspace_id, domain, status, is_primary) VALUES (2, 'rifadoze.com', 'active', 1)");
        $pdo->exec("INSERT INTO audit_log (created_at, updated_at, actor_name, workspace_id, entity, action, entity_id, entity_label, summary)
            VALUES ('2026-12-08 12:00:00', '2026-12-08 12:00:00', 'Bruno', 2, 'visual-editor', 'save', '9', 'Booster', 'Bruno salvou página \"Booster\"')");
        // Antes da edição: 100 visitas e 20 pagos (20%). Depois: 100 visitas e 5 pagos (5%).
        $ev = $pdo->prepare("INSERT INTO conversion_events (workspace_id, event_name, created_at) VALUES (2, 'view', ?)");
        $or = $pdo->prepare("INSERT INTO orders (workspace_id, status, upsell_amount, paid_at, created_at) VALUES (2, 'paid', 10, ?, ?)");
        for ($i = 0; $i < 100; $i++) { $ev->execute(['2026-12-05 10:00:00']); $ev->execute(['2026-12-09 10:00:00']); }
        for ($i = 0; $i < 20; $i++) $or->execute(['2026-12-05 11:00:00', '2026-12-05 11:00:00']);
        for ($i = 0; $i < 5; $i++) $or->execute(['2026-12-09 11:00:00', '2026-12-09 11:00:00']);

        $dir = new ClientDirectory($pdo, new ClientStats($pdo, $this->now()));
        $rows = $dir->rows(null);
        $ids = array_column($rows, 'id');
        sort($ids);
        $this->assertEquals([2, 3], $ids, 'Só merchants, parceiro e agência ficam fora');
        $ze = array_values(array_filter($rows, fn($r) => $r['id'] === 2))[0];
        $this->assertEquals('rifadoze.com', $ze['domain']);
        $this->assertEquals('RZ', $ze['initials']);
        $this->assertTrue($ze['next_step']['suggested']);
        $this->assertEquals($ze['health']['score'], (new ClientProfileRepository($pdo))->get(2)['health_score'], 'Saúde fica guardada na ficha');
        $this->assertEquals([2], array_column($dir->rows([2]), 'id'), 'Escopo limitado aos ids visíveis');
        $this->assertEquals([10], array_keys($dir->managers()));

        $dir->notes()->add(2, 'Cliente pediu ajuste', 'note', 10, 'Ana Gestora');
        $dir->tasks()->create(2, 'Revisar booster', 10, '2026-12-10');
        $d = $dir->detail(2);
        $this->assertEquals('conversion_after_edit', $d['banner']['kind']);
        $this->assertEquals('Bruno', $d['banner']['who']);
        $this->assertStringContains('75%', $d['banner']['title']);
        $types = array_column($d['timeline'], 'type');
        $this->assertTrue(in_array('edit', $types, true) && in_array('note', $types, true) && in_array('task', $types, true), 'Linha do tempo junta notas, tarefas e edições');
        $this->assertEquals(14, count($d['chart']['days']));
        $this->assertEquals('Ana Gestora', $d['tasks'][0]['assignee_name']);
        $this->assertEquals('Revisar booster', $d['client']['next_step']['title']);
        $this->assertEquals(5, count($d['funnel']));
        $this->assertTrue($dir->detail(4) === null, 'Parceiro não é cliente');
    }

    public function testBannerFallsBackToSalesDrop(): void
    {
        $b = Timeline::criticalBanner(null, null, [], -55.0, '2026-12-09 18:00:00');
        $this->assertEquals('sales_drop', $b['kind']);
        $this->assertTrue(Timeline::criticalBanner(null, null, [], -10.0, '2026-12-09 18:00:00') === null);
        $a = Timeline::criticalBanner(null, null, [['title' => 'Gateway fora', 'detail' => '', 'critical' => true, 'created_at' => 'x']], null, '2026-12-09 18:00:00');
        $this->assertEquals('Gateway fora', $a['title']);
    }
}
