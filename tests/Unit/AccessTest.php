<?php

namespace Tests\Unit;

use App\Auth\Access;
use App\Database\Migrator;
use App\Hub\Badges;
use App\Hub\Search;
use App\Hub\Team;
use App\Repositories\WorkspaceRepository;
use PDO;
use Tests\TestCase;

/** Frente 1 (upScale 2.0): papéis de equipe, escopo de clientes, busca e números do menu. */
class AccessTest extends TestCase
{
    private function db(): PDO
    {
        Access::flush();
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        (new Migrator($pdo, 'sqlite', __DIR__ . '/../../migrations'))->run();
        $ins = $pdo->prepare("INSERT INTO workspaces (id, parent_id, type, name, slug, custom_domain, api_token_hash, admin_token_hash) VALUES (?, ?, ?, ?, ?, ?, 'x', ?)");
        $ins->execute([10, null, 'super_admin', 'Admin upScale', 'admin-upscale', null, 'h10']);
        $ins->execute([20, null, 'merchant', 'Rifa do Sol', 'rifa-sol', 'rifasol.com.br', 'h20']);
        $ins->execute([30, null, 'partner_whitelabel', 'Parceiro Lua', 'parceiro-lua', null, 'h30']);
        $ins->execute([31, 30, 'merchant', 'Sorteio Estrela', 'sorteio-estrela', null, 'h31']);
        $ins->execute([40, null, 'merchant', 'Prêmios Mar', 'premios-mar', null, 'h40']);
        $pdo->exec("INSERT INTO users (id, name, email, password_hash) VALUES (1, 'Ana Admin', 'ana@x.com', 'h'), (2, 'Bruno Gestor', 'bruno@x.com', 'h'), (3, 'Carla Operadora', 'carla@x.com', 'h')");
        $pdo->exec("INSERT INTO workspace_memberships (workspace_id, user_id, role) VALUES (10, 1, 'super_admin')");
        return $pdo;
    }

    private function ws(PDO $pdo, int $id): object
    {
        return (new WorkspaceRepository($pdo))->findById($id);
    }

    public function testVisibleWorkspacesPerRole(): void
    {
        $pdo = $this->db();
        $team = new Team($pdo);
        $team->setRole(2, 'account_manager');
        $team->assign([2], [20, 31], 'add');

        $this->assertEquals(null, Access::visibleWorkspaceIds($pdo, ['role' => 'super_admin', 'workspace' => null]));
        $this->assertEquals([20, 31], Access::visibleWorkspaceIds($pdo, ['role' => 'account_manager', 'workspace' => null, 'user_id' => 2]));
        $this->assertEquals([], Access::visibleWorkspaceIds($pdo, ['role' => 'operator', 'workspace' => null, 'user_id' => 3]));
        $this->assertEquals([30, 31], Access::visibleWorkspaceIds($pdo, ['role' => 'partner_admin', 'workspace' => $this->ws($pdo, 30)]));
        $this->assertEquals([20], Access::visibleWorkspaceIds($pdo, ['role' => 'merchant_admin', 'workspace' => $this->ws($pdo, 20)]));
        $this->assertEquals([], Access::visibleWorkspaceIds($pdo, ['role' => 'desconhecido']));

        $gestor = ['role' => 'account_manager', 'workspace' => null, 'user_id' => 2];
        $this->assertTrue(Access::canSeeWorkspace($pdo, $gestor, 31));
        $this->assertFalse(Access::canSeeWorkspace($pdo, $gestor, 40));
        $this->assertEquals(['w.id IN (?,?)', [20, 31]], Access::scopeSql($pdo, $gestor, 'w.id'));
        $this->assertEquals(['1=1', []], Access::scopeSql($pdo, ['role' => 'super_admin'], 'w.id'));
        $this->assertEquals(['1=0', []], Access::scopeSql($pdo, ['role' => 'operator', 'user_id' => 3], 'w.id'));
    }

    public function testPermissionMatrix(): void
    {
        $am = ['role' => 'account_manager'];
        $op = ['role' => 'operator'];
        $sa = ['role' => 'super_admin'];
        foreach (Access::PERMS as $p) $this->assertTrue(Access::can($sa, $p), "super_admin sem $p");
        $this->assertTrue(Access::can($am, 'finance.read'));
        $this->assertFalse(Access::can($am, 'finance.write'));
        $this->assertTrue(Access::can($am, 'gateway.edit'));
        $this->assertTrue(Access::can($am, 'pages.edit'));
        $this->assertFalse(Access::can($am, 'team.manage'));
        $this->assertFalse(Access::can($am, 'partners.manage'));
        $this->assertTrue(Access::can($op, 'pages.edit'));
        $this->assertFalse(Access::can($op, 'gateway.edit'));
        $this->assertFalse(Access::can($op, 'finance.read'));
        $this->assertFalse(Access::can(['role' => 'merchant_admin'], 'team.manage'));
        $this->assertFalse(Access::can([], 'pages.edit'));
    }

    public function testRoleChangesKeepSuperAdminAndTeamRolesApart(): void
    {
        $pdo = $this->db();
        $team = new Team($pdo);
        $team->setRole(2, 'super_admin');
        $this->assertEquals('super_admin', $team->roleOf(2));
        $team->setRole(2, 'operator');
        $this->assertEquals('operator', $team->roleOf(2));
        $this->assertEquals(0, (int) $pdo->query("SELECT COUNT(*) FROM workspace_memberships WHERE user_id = 2 AND role = 'super_admin'")->fetchColumn());

        // Lote: super admin é ignorado; replace troca a lista; remove tira; workspace administrativo nunca entra.
        $team->setRole(3, 'account_manager');
        $this->assertEquals(2, $team->assign([1, 2, 3], [20, 40, 10], 'add'));
        $this->assertEquals([20, 40], Access::assignedWorkspaceIds($pdo, 2));
        $this->assertEquals([], Access::assignedWorkspaceIds($pdo, 1));
        $team->assign([2], [31], 'replace');
        $team->assign([3], [40], 'remove');
        $this->assertEquals([31], Access::assignedWorkspaceIds($pdo, 2));
        $this->assertEquals([20], Access::assignedWorkspaceIds($pdo, 3));

        $list = $team->list();
        $this->assertEquals(['super_admin', 'account_manager', 'operator'], array_column($list, 'role'));
        $this->assertEquals([['id' => 31, 'name' => 'Sorteio Estrela']], $list[2]['clients']);

        // Convite: nunca devolve senha e já sai com papel e clientes.
        $id = $team->create('Diego', 'diego@x.com', 'operator', [20, 40]);
        $this->assertEquals('operator', $team->roleOf($id));
        $this->assertEquals([20, 40], Access::assignedWorkspaceIds($pdo, $id));
        $threw = false;
        try { $team->create('Outro', 'DIEGO@x.com', 'operator'); } catch (\InvalidArgumentException $e) { $threw = true; }
        $this->assertTrue($threw, 'e-mail repetido deveria ser recusado');
    }

    public function testSearchRespectsAccessAndMasksPhones(): void
    {
        $pdo = $this->db();
        $team = new Team($pdo);
        $team->setRole(2, 'account_manager');
        $team->assign([2], [20], 'add');
        $pdo->exec("INSERT INTO upsell_offers (id, workspace_id, title, slug) VALUES (5, 20, 'Raspadinha do Sol', 'raspa-sol'), (6, 40, 'Raspadinha do Mar', 'raspa-mar')");
        $pdo->exec("INSERT INTO customers (id, workspace_id, name, phone) VALUES (7, 20, 'Joana Silva', '(11) 98765-4321'), (8, 40, 'Pedro Lima', '11 98765-4321')");
        $pdo->exec("INSERT INTO orders (id, workspace_id, customer_id, status, total_amount) VALUES (100, 20, 7, 'paid', 19.9), (101, 40, 8, 'paid', 29.9)");

        $search = new Search($pdo);
        $sa = ['role' => 'super_admin', 'workspace' => null];
        $gestor = ['role' => 'account_manager', 'workspace' => null, 'user_id' => 2];

        $r = $search->run($sa, 'raspadinha');
        $this->assertEquals(2, count($r['paginas']));
        $r = $search->run($gestor, 'raspadinha');
        $this->assertEquals([5], array_column($r['paginas'], 'id'));

        $this->assertEquals([20], array_column($search->run($gestor, 'rifasol.com')['clientes'], 'id'));
        $this->assertEquals([], $search->run($gestor, 'Prêmios')['clientes']);
        $this->assertEquals([], $search->run($sa, 'admin')['clientes'], 'workspace administrativo não é cliente');

        $r = $search->run($sa, '11 98765-4321');
        $this->assertEquals([101, 100], array_column($r['pedidos'], 'id'));
        $r = $search->run($gestor, '11987654321');
        $this->assertEquals([100], array_column($r['pedidos'], 'id'));
        $json = json_encode($r, JSON_UNESCAPED_UNICODE);
        $this->assertFalse(str_contains($json, '98765'), 'telefone inteiro não pode sair na busca');
        $this->assertStringContains('(11) •••••-4321', $json);
        $this->assertFalse(str_contains($json, 'Silva'), 'só o primeiro nome do comprador');

        $this->assertEquals([100], array_column($search->run($gestor, '#100')['pedidos'], 'id'));
        $this->assertEquals([], $search->run($gestor, '#101')['pedidos']);
        $this->assertEquals(['clientes' => [], 'paginas' => [], 'pedidos' => []], $search->run($sa, 'a'));
        // Curingas do LIKE são texto comum.
        $this->assertEquals([], $search->run($sa, '%%')['clientes']);
        $this->assertEquals('', Search::maskPhone('123'));
        $this->assertEquals('(21) •••••-0000', Search::maskPhone('+55 21 91234-0000'));
    }

    public function testBadgesCountZeroWithoutTablesAndScopeWithThem(): void
    {
        $pdo = $this->db();
        // Independe das migrations das frentes 5 e 6: sem as tabelas, conta 0.
        $pdo->exec('DROP TABLE IF EXISTS alerts');
        $pdo->exec('DROP TABLE IF EXISTS error_groups');
        $this->assertEquals(['alerts' => 0, 'errors' => 0, 'health' => 0, 'approvals' => 0], Badges::count($pdo, ['role' => 'super_admin']));
        $this->assertFalse(Badges::tableExists($pdo, 'alerts; DROP TABLE users'));

        $pdo->exec("CREATE TABLE alerts (id INTEGER PRIMARY KEY, workspace_id INTEGER, status TEXT)");
        $pdo->exec("CREATE TABLE error_groups (id INTEGER PRIMARY KEY, workspace_id INTEGER NULL, status TEXT)");
        $pdo->exec("INSERT INTO alerts (workspace_id, status) VALUES (20, 'aberto'), (20, 'aberto'), (40, 'aberto'), (20, 'resolvido'), (20, 'visto')");
        $pdo->exec("INSERT INTO error_groups (workspace_id, status) VALUES (20, 'novo'), (0, 'novo'), (40, 'ignorado')");
        $team = new Team($pdo);
        $team->setRole(2, 'account_manager');
        $team->assign([2], [20], 'add');

        $this->assertEquals(['alerts' => 3, 'errors' => 2, 'health' => 0, 'approvals' => 0], Badges::count($pdo, ['role' => 'super_admin']));
        $this->assertEquals(['alerts' => 2, 'errors' => 1, 'health' => 0], Badges::count($pdo, ['role' => 'account_manager', 'user_id' => 2]));
        $this->assertEquals(['alerts' => 0, 'errors' => 0, 'health' => 0], Badges::count($pdo, ['role' => 'operator', 'user_id' => 3]));
    }
}
