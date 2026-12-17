<?php

namespace Tests\Integration;

use App\Hub\Team;
use PDO;
use Tests\TestCase;

/**
 * Frente 1 (upScale 2.0): sobe o servidor embutido com um SQLite temporário e confere, por HTTP,
 * login da equipe, auth-status, recusa dos endpoints antigos, equipe.php, search.php e badges.php.
 */
class TeamAccessEndpointsTest extends TestCase
{
    private const SUPER_TOKEN = 'super-token-teste-frente-1-nunca-no-navegador';
    private const PASS = 'senha-da-equipe-de-teste-123';

    private static $proc = null;
    private static string $baseUrl = '';
    private static string $dbPath = '';
    private static string $logDir = '';
    private static ?PDO $pdo = null;

    protected function setUp(): void
    {
        if (self::$proc !== null) {
            return;
        }
        $root = realpath(__DIR__ . '/../..');
        self::$dbPath = sys_get_temp_dir() . '/upscale_team_' . getmypid() . '.sqlite';
        self::$logDir = sys_get_temp_dir() . '/upscale_team_logs_' . getmypid();
        @mkdir(self::$logDir, 0700, true);
        @unlink(self::$dbPath);
        $env = $this->serverEnv();

        $proc = proc_open([PHP_BINARY, $root . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($proc);

        $pdo = new PDO('sqlite:' . self::$dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        self::$pdo = $pdo;

        $ins = $pdo->prepare("INSERT INTO workspaces (id, type, name, slug, api_token_hash, admin_token_hash, status) VALUES (?, ?, ?, ?, ?, ?, 'active')");
        $ins->execute([900, 'super_admin', 'Admin upScale', 'admin-upscale', 'a900', 'b900']);
        $ins->execute([920, 'merchant', 'Rifa Alfa Teste', 'rifa-alfa-teste', 'a920', 'b920']);
        $ins->execute([940, 'merchant', 'Rifa Beta Teste', 'rifa-beta-teste', 'a940', 'b940']);
        $hash = password_hash(self::PASS, PASSWORD_DEFAULT);
        $u = $pdo->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)');
        $u->execute(['Gestor Teste', 'gestor.f1@example.com', $hash]);
        $gestor = (int) $pdo->lastInsertId();
        $u->execute(['Operador Teste', 'operador.f1@example.com', $hash]);
        $operador = (int) $pdo->lastInsertId();
        $team = new Team($pdo);
        $team->setRole($gestor, 'account_manager');
        $team->assign([$gestor], [920], 'add');
        $team->setRole($operador, 'operator');

        $port = random_int(40001, 55000);
        self::$baseUrl = "http://127.0.0.1:{$port}";
        self::$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $root . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p2, $root, $env);
        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', $port)) break;
            usleep(100000);
        }
        register_shutdown_function(function () {
            if (self::$proc) proc_terminate(self::$proc);
            @unlink(self::$dbPath);
        });
    }

    private function serverEnv(): array
    {
        $env = getenv();
        unset($env['APP_ENV']);
        return array_merge($env, [
            'ANTHROPIC_API_KEY' => '',
            'SMTP_PASSWORD'     => '', // convite sem e-mail real
            'DB_DRIVER'         => 'sqlite',
            'DB_SQLITE_PATH'    => self::$dbPath,
            'SUPER_ADMIN_TOKEN' => self::SUPER_TOKEN,
            'ADMIN_USER'        => 'admin',
            'ADMIN_PASSWORD'    => 'senha-master-frente-1-teste',
            'LOG_DIR'           => self::$logDir,
        ]);
    }

    private function http(string $method, string $path, ?array $json = null, ?string $token = null): array
    {
        $headers = ['Content-Type: application/json', 'Host: 127.0.0.1'];
        if ($token) $headers[] = 'Authorization: Bearer ' . $token;
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers),
            'content' => $json !== null ? json_encode($json) : '', 'ignore_errors' => true, 'timeout' => 10,
        ]]);
        $body = @file_get_contents(self::$baseUrl . $path, false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $status = (int) $m[1];
        }
        return [$status, json_decode((string) $body, true), (string) $body];
    }

    /** Segredo do app autenticador de cada pessoa da equipe (cadastrado no primeiro login). */
    private static array $totp = [];

    /**
     * Login da equipe com duas etapas obrigatórias (decisão do CTO): no primeiro login o servidor devolve o QR
     * para cadastrar; nos seguintes pede o código. Cada código vale uma vez: tenta o intervalo atual e os vizinhos.
     */
    private function teamLogin(string $email): array
    {
        $body = ['email' => $email, 'password' => self::PASS];
        [$s, $d] = $this->http('POST', '/api/admin/login.php', $body);
        $this->assertEquals(401, $s, 'Equipe não entra só com a senha.');
        if (!isset(self::$totp[$email])) {
            $this->assertEquals('otp_setup_required', $d['status'] ?? null, 'Sem o app cadastrado: cadastra no login.');
            $this->assertStringContains('data:image/svg+xml', (string) ($d['qr_svg'] ?? ''));
            $this->assertTrue(empty($d['token']), 'Nenhuma sessão antes do código.');
            self::$totp[$email] = (string) $d['secret'];
        } else {
            $this->assertEquals('otp_required', $d['status'] ?? null);
        }
        $step = \App\Auth\Totp::step();
        foreach ([$step, $step + 1, $step - 1] as $st) {
            [$s, $d] = $this->http('POST', '/api/admin/login.php', $body + ['otp' => \App\Auth\Totp::code(self::$totp[$email], $st)]);
            if ($s === 200) break;
        }
        return [$s, $d];
    }

    private function login(string $email): string
    {
        [$s, $d] = $this->teamLogin($email);
        $this->assertEquals(200, $s, 'login da equipe falhou: ' . json_encode($d));
        return (string) $d['token'];
    }

    public function testTeamMemberSeesOnlyAssignedClientsAndOldEndpointsRefuse(): void
    {
        $first = !isset(self::$totp['gestor.f1@example.com']);
        [$s, $d] = $this->teamLogin('gestor.f1@example.com');
        $this->assertEquals(200, $s);
        if ($first) $this->assertEquals(8, count($d['recovery_codes'] ?? []), 'O cadastro no login devolve os códigos de recuperação uma vez.');
        $this->assertEquals('account_manager', $d['role']);
        $this->assertEquals('/hub/v2/index.html', $d['redirect']);
        $token = (string) $d['token'];

        [$s, $d] = $this->http('GET', '/api/admin/auth-status.php', null, $token);
        $this->assertEquals(200, $s);
        $this->assertEquals('account_manager', $d['role']);
        $this->assertEquals('account_manager', $d['auth']['role']);
        $this->assertEquals([920], array_column($d['accessible_workspaces'], 'id'));
        $this->assertEquals([920], array_column($d['auth']['accessible_workspaces'], 'id'));
        $this->assertTrue(in_array('gateway.edit', $d['perms'], true));
        $this->assertFalse(in_array('finance.write', $d['perms'], true));
        $this->assertArrayHasKey('alerts', $d['badges']);

        // Endpoints antigos não conhecem o papel novo: recusam em vez de abrir dados.
        [$s] = $this->http('GET', '/api/admin/workspaces.php', null, $token);
        $this->assertEquals(401, $s);
        [$s] = $this->http('GET', '/api/admin/users.php?workspace_id=940', null, $token);
        $this->assertEquals(401, $s);

        [$s, $d] = $this->http('GET', '/api/admin/v2/search.php?q=' . urlencode('Rifa'), null, $token);
        $this->assertEquals(200, $s);
        $this->assertEquals([920], array_column($d['clientes'], 'id'));

        [$s, $d] = $this->http('GET', '/api/admin/v2/badges.php', null, $token);
        $this->assertEquals(200, $s);
        $this->assertArrayHasKey('errors', $d);

        [$s] = $this->http('GET', '/api/admin/v2/equipe.php', null, $token);
        $this->assertEquals(403, $s);
        [$s] = $this->http('GET', '/api/admin/v2/badges.php');
        $this->assertEquals(401, $s);
    }

    public function testTwoFactorIsMandatoryForTeamAndSuperAdminAndCanBeReset(): void
    {
        // Decisão do CTO: obrigatório para super_admin e equipe; cadastro no próprio login.
        $email = 'operador.f1@example.com';
        $token = $this->login($email);
        $uid = (int) self::$pdo->query("SELECT id FROM users WHERE email = '{$email}'")->fetchColumn();
        [$s, $d] = $this->http('POST', '/api/admin/two-factor.php', ['action' => 'disable', 'code' => \App\Auth\Totp::code(self::$totp[$email], \App\Auth\Totp::step())], $token);
        $this->assertEquals(409, $s, 'Equipe não desliga as duas etapas.');

        [$s, $d] = $this->http('GET', '/api/admin/v2/equipe.php', null, self::SUPER_TOKEN);
        $row = array_values(array_filter($d['team'], fn($u) => $u['email'] === $email))[0] ?? [];
        $this->assertTrue($row['two_factor'] ?? false, 'A tela de equipe mostra quem já cadastrou.');

        // Celular perdido: o super admin apaga; a sessão cai e o próximo login pede o cadastro de novo.
        [$s] = $this->http('POST', '/api/admin/v2/equipe.php', ['action' => 'reset_2fa', 'user_id' => $uid], self::SUPER_TOKEN);
        $this->assertEquals(200, $s);
        $this->assertEquals(401, $this->http('GET', '/api/admin/auth-status.php', null, $token)[0], 'A sessão antiga cai.');
        unset(self::$totp[$email]);
        [$s] = $this->teamLogin($email);
        $this->assertEquals(200, $s, 'Cadastra o app novo no login.');

        // Super admin cadastrado pelo painel (e-mail e senha) também cadastra no login.
        self::$pdo->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)')->execute(['Super Teste', 'super.f1@example.com', password_hash(self::PASS, PASSWORD_DEFAULT)]);
        $sid = (int) self::$pdo->lastInsertId();
        self::$pdo->prepare("INSERT INTO workspace_memberships (workspace_id, user_id, role) VALUES (900, ?, 'super_admin')")->execute([$sid]);
        [$s, $d] = $this->teamLogin('super.f1@example.com');
        $this->assertEquals(200, $s);
        $this->assertEquals('super_admin', $d['role'] ?? null);
        $this->assertEquals(8, count($d['recovery_codes'] ?? []));
    }

    public function testSuperAdminManagesTeamWithoutEverSeeingPasswords(): void
    {
        [$s, $d] = $this->http('GET', '/api/admin/v2/equipe.php', null, self::SUPER_TOKEN);
        $this->assertEquals(200, $s);
        $emails = array_column($d['team'], 'email');
        $this->assertTrue(in_array('gestor.f1@example.com', $emails, true));
        $ids = array_column($d['clients'], 'id');
        $this->assertTrue(in_array(920, $ids, true) && in_array(940, $ids, true));
        $this->assertFalse(in_array(900, $ids, true), 'workspace administrativo não é cliente');

        [$s, $d, $raw] = $this->http('POST', '/api/admin/v2/equipe.php', ['action' => 'invite', 'name' => 'Nova Pessoa', 'email' => 'nova.f1@example.com', 'role' => 'operator', 'workspace_ids' => [940]], self::SUPER_TOKEN);
        $this->assertEquals(201, $s, $raw);
        $this->assertFalse(str_contains(strtolower($raw), 'password'), 'resposta do convite não pode ter senha');
        $this->assertFalse($d['invite_sent']);
        $newId = (int) $d['user_id'];

        [$s, $d] = $this->http('POST', '/api/admin/v2/equipe.php', ['action' => 'invite', 'name' => 'Repetida', 'email' => 'NOVA.f1@example.com', 'role' => 'operator'], self::SUPER_TOKEN);
        $this->assertEquals(400, $s);

        [$s, $d] = $this->http('POST', '/api/admin/v2/equipe.php', ['action' => 'assign', 'user_ids' => [$newId], 'workspace_ids' => [920], 'mode' => 'add'], self::SUPER_TOKEN);
        $this->assertEquals(200, $s);
        [, $d, $raw] = $this->http('GET', '/api/admin/v2/equipe.php', null, self::SUPER_TOKEN);
        $this->assertFalse(str_contains($raw, 'password_hash'));
        foreach ($d['team'] as $m) {
            if ($m['id'] === $newId) $this->assertEquals([920, 940], array_column($m['clients'], 'id'));
        }

        // Trocar o papel derruba a sessão aberta (entra de novo com o papel novo).
        $token = $this->login('operador.f1@example.com');
        [$s, $d] = $this->http('GET', '/api/admin/auth-status.php', null, $token);
        $this->assertEquals('operator', $d['role']);
        $this->assertEquals([], $d['accessible_workspaces']);
        $opId = (int) self::$pdo->query("SELECT id FROM users WHERE email = 'operador.f1@example.com'")->fetchColumn();
        [$s] = $this->http('POST', '/api/admin/v2/equipe.php', ['action' => 'set_role', 'user_id' => $opId, 'role' => 'account_manager'], self::SUPER_TOKEN);
        $this->assertEquals(200, $s);
        [$s] = $this->http('GET', '/api/admin/auth-status.php', null, $token);
        $this->assertEquals(401, $s);

        [$s] = $this->http('POST', '/api/admin/v2/equipe.php', ['action' => 'set_role', 'user_id' => $opId, 'role' => 'dono'], self::SUPER_TOKEN);
        $this->assertEquals(400, $s);
    }

    /** Cria um super admin com as 2 etapas já ativas e devolve [id, token]. */
    private function superAdmin(string $email): array
    {
        self::$pdo->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)')->execute([$email, $email, password_hash(self::PASS, PASSWORD_DEFAULT)]);
        $id = (int) self::$pdo->lastInsertId();
        self::$pdo->prepare("INSERT INTO workspace_memberships (workspace_id, user_id, role) VALUES (900, ?, 'super_admin')")->execute([$id]);
        return [$id, $this->login($email)];
    }

    private function freshCode(string $email): string
    {
        self::$pdo->prepare('UPDATE users SET totp_last_step = NULL WHERE email = ?')->execute([$email]);
        return \App\Auth\Totp::code(self::$totp[$email], \App\Auth\Totp::step());
    }

    /** D-35: apagar cliente sempre; estorno e repasse acima de R$ 1.000. */
    public function testIrreversibleOperationsNeedASecondApproval(): void
    {
        self::$pdo->exec("DELETE FROM workspace_memberships WHERE role = 'super_admin'");
        $mkClient = function (int $id, string $name) {
            self::$pdo->prepare("INSERT INTO workspaces (id, type, name, slug, api_token_hash, admin_token_hash, status) VALUES (?, 'merchant', ?, ?, ?, ?, 'active')")->execute([$id, $name, 's' . $id, 'a' . $id, 'b' . $id]);
        };
        $mkInvoice = function (float $amount, string $day): int {
            self::$pdo->prepare("INSERT INTO billing_invoices (workspace_id, period_start, period_end, amount, status, paid_at) VALUES (940, ?, ?, ?, 'paid', '2026-12-10 10:00:00')")->execute([$day, $day, $amount]);
            return (int) self::$pdo->lastInsertId();
        };
        $exists = fn(int $id) => (bool) self::$pdo->query("SELECT COUNT(*) FROM workspaces WHERE id = {$id}")->fetchColumn();
        $invStatus = fn(int $id) => self::$pdo->query("SELECT status FROM billing_invoices WHERE id = {$id}")->fetchColumn();
        $mkClient(961, 'Apagar Um');
        $mkClient(962, 'Apagar Dois');
        [$aId, $a] = $this->superAdmin('dono.ap@example.com');
        $del = fn(int $id, string $name, string $tok, array $more = []) => $this->http('POST', '/api/admin/v2/manutencao.php', ['action' => 'delete_client', 'workspace_id' => $id, 'confirm' => $name] + $more, $tok);

        // Um super admin só: a segunda confirmação é o código dele. O token fixo não serve.
        [$s, $d] = $del(961, 'Apagar Um', self::SUPER_TOKEN);
        $this->assertEquals(403, $s);
        [$s, $d] = $del(961, 'Apagar Um', $a);
        $this->assertEquals(409, $s);
        $this->assertEquals('second_factor_required', $d['code']);
        [$s] = $del(961, 'Apagar Um', $a, ['approval_secret' => '000000']);
        $this->assertEquals(409, $s);
        $this->assertTrue($exists(961), 'Sem o código certo nada é apagado.');
        [$s, , $raw] = $del(961, 'Apagar Um', $a, ['approval_secret' => $this->freshCode('dono.ap@example.com')]);
        $this->assertEquals(200, $s, $raw);
        $this->assertFalse($exists(961));

        // Estorno: até R$ 1.000 direto; acima pede o código, também pela tela antiga e ao reabrir.
        $small = $mkInvoice(1000.00, '2026-12-01');
        $big = $mkInvoice(1000.01, '2026-12-02');
        [$s, , $raw] = $this->http('POST', '/api/admin/v2/financeiro.php', ['action' => 'cancel', 'invoice_id' => $small, 'reason' => 'teste'], $a);
        $this->assertEquals(200, $s, $raw);
        [$s] = $this->http('POST', '/api/admin/v2/financeiro.php', ['action' => 'cancel', 'invoice_id' => $big, 'reason' => 'teste'], $a);
        $this->assertEquals(409, $s);
        foreach (['cancelled', 'refunded', 'open'] as $to) {
            [$s] = $this->http('POST', '/api/admin/billing.php', ['action' => 'set_status', 'invoice_id' => $big, 'status' => $to], $a);
            $this->assertEquals(409, $s, $to);
        }
        $this->assertEquals('paid', $invStatus($big));

        // Com outro super admin, vira pedido: quem pediu não aprova, o outro aprova e roda uma vez só.
        [$bId, $b] = $this->superAdmin('socio.ap@example.com');
        [$s, $d] = $del(962, 'Apagar Dois', $a, ['approval_secret' => $this->freshCode('dono.ap@example.com')]);
        $this->assertEquals(202, $s, 'Com dois super admins o código próprio não basta.');
        $req = (int) $d['approval_id'];
        $this->assertTrue($exists(962));
        $act = fn(string $action, int $id, string $tok) => $this->http('POST', '/api/admin/v2/aprovacoes.php', ['action' => $action, 'id' => $id], $tok);
        $this->assertEquals(422, $act('approve', $req, $a)[0]);
        $this->assertEquals(422, $act('approve', $req, self::SUPER_TOKEN)[0]);
        [, $d] = $this->http('GET', '/api/admin/v2/badges.php', null, $b);
        $this->assertEquals(1, $d['approvals']);
        [$s, , $raw] = $act('approve', $req, $b);
        $this->assertEquals(200, $s, $raw);
        $this->assertFalse($exists(962));
        $this->assertEquals(422, $act('approve', $req, $b)[0]);

        // Recusado não executa; aprovado estorna.
        $ask = fn() => $this->http('POST', '/api/admin/v2/financeiro.php', ['action' => 'cancel', 'invoice_id' => $big, 'reason' => 'valor errado'], $a);
        $id1 = (int) $ask()[1]['approval_id'];
        $this->assertEquals(200, $act('reject', $id1, $b)[0]);
        $this->assertEquals('paid', $invStatus($big));
        $id2 = (int) $ask()[1]['approval_id'];
        $this->assertEquals(200, $act('approve', $id2, $b)[0]);
        $this->assertEquals('refunded', $invStatus($big));

        // Repasse acima do limite.
        self::$pdo->exec("INSERT INTO workspaces (id, type, name, slug, api_token_hash, admin_token_hash, status) VALUES (970, 'partner_whitelabel', 'Parceiro Ap', 's970', 'a970', 'b970', 'active')");
        $now = gmdate('Y-m-d H:i:s');
        self::$pdo->exec("INSERT INTO partner_payouts (partner_id, total, items_count, status, created_at, updated_at) VALUES (970, 2500, 1, 'agendado', '$now', '$now')");
        $pay = (int) self::$pdo->lastInsertId();
        [$s, $d, $raw] = $this->http('POST', '/api/admin/v2/parceiros.php', ['action' => 'pay_batch', 'payout_id' => $pay, 'receipt_url' => '/uploads/comprovante.png'], $a);
        $this->assertEquals(202, $s, $raw);
        $this->assertEquals('agendado', self::$pdo->query("SELECT status FROM partner_payouts WHERE id = $pay")->fetchColumn());
        [$s, , $raw] = $act('approve', (int) $d['approval_id'], $b);
        $this->assertEquals(200, $s, $raw);
        $this->assertEquals('pago', self::$pdo->query("SELECT status FROM partner_payouts WHERE id = $pay")->fetchColumn());

        // Equipe não vê as aprovações.
        $this->assertEquals(403, $this->http('GET', '/api/admin/v2/aprovacoes.php', null, $this->login('gestor.f1@example.com'))[0]);
    }
}
