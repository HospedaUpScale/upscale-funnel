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

    private function login(string $email): string
    {
        [$s, $d] = $this->http('POST', '/api/admin/login.php', ['email' => $email, 'password' => self::PASS]);
        $this->assertEquals(200, $s, 'login da equipe falhou: ' . json_encode($d));
        return (string) $d['token'];
    }

    public function testTeamMemberSeesOnlyAssignedClientsAndOldEndpointsRefuse(): void
    {
        [$s, $d] = $this->http('POST', '/api/admin/login.php', ['email' => 'gestor.f1@example.com', 'password' => self::PASS]);
        $this->assertEquals(200, $s);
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
}
