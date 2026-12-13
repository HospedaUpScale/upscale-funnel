<?php

namespace Tests\Integration;

use App\Partners\Partners;
use App\Partners\Signups;
use PDO;
use Tests\TestCase;

/** Parceiro se cadastra pelo link e só entra depois de aceito, com a senha que ele mesmo escolheu. */
class PartnerSignupTest extends TestCase
{
    public function testSignupWaitsForApprovalAndKeepsOwnPassword(): void
    {
        $root = realpath(__DIR__ . '/../..');
        $db = sys_get_temp_dir() . '/upscale_psign_' . getmypid() . '.sqlite';
        @unlink($db);
        $env = array_merge(getenv(), ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => $db]);
        $proc = proc_open([PHP_BINARY, $root . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($proc);
        $p = new PDO('sqlite:' . $db);
        $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $partner = Partners::create($p, ['name' => 'Sorteamos', 'pct' => 15, 'base' => 'agency_revenue']);
        $pid = (int)($partner['id'] ?? $partner['partner_id']);
        $t = Signups::token($p, $pid);
        $this->assertEquals($t, Signups::token($p, $pid), 'mesmo link enquanto não trocar');
        $this->assertEquals('Sorteamos', Signups::partnerForToken($p, $t)['name']);

        Signups::submit($p, $t, ['name' => 'Lucas Sorteamos', 'email' => 'Lucas@Sorteamos.com', 'phone' => '(62) 99999-0000', 'password' => 'senhaDele123']);
        $pend = Signups::pending($p, $pid);
        $this->assertEquals(1, count($pend));
        $this->assertEquals(0, (int)$p->query("SELECT COUNT(*) FROM users WHERE email = 'lucas@sorteamos.com'")->fetchColumn(), 'sem login antes de aceitar');

        Signups::accept($p, $pid, $pend[0]['id']);
        $u = $p->query("SELECT id, password_hash FROM users WHERE email = 'lucas@sorteamos.com'")->fetch();
        $this->assertTrue(password_verify('senhaDele123', $u['password_hash']), 'entra com a senha que escolheu');
        $role = $p->query('SELECT role FROM workspace_memberships WHERE workspace_id = ' . $pid . ' AND user_id = ' . (int)$u['id'])->fetchColumn();
        $this->assertEquals('partner_admin', $role);
        $this->assertEquals(0, count(Signups::pending($p, $pid)));
        $this->assertEquals('', $p->query('SELECT password_hash FROM partner_signups')->fetchColumn(), 'hash não fica guardado no pedido');

        // Link trocado: o antigo para de valer
        $t2 = Signups::token($p, $pid, true);
        $this->assertTrue($t2 !== $t);
        $this->assertTrue(Signups::partnerForToken($p, $t) === null);
        @unlink($db);
    }
}
