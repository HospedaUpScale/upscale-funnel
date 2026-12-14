<?php

namespace Tests\Integration;

use App\Pix\GatewayFactory;
use App\Security\RateLimiter;
use App\Support\SharedState;
use PDO;
use Tests\TestCase;

/**
 * Estado compartilhado entre containers no banco (migration 0067): limite de acessos e marcas da FastSoft.
 */
class SharedStateTest extends TestCase
{
    private static ?PDO $pdo = null;

    protected function setUp(): void
    {
        if (!self::$pdo) {
            $root = realpath(__DIR__ . '/../..');
            $db = sys_get_temp_dir() . '/upscale_shared_' . getmypid() . '.sqlite';
            @unlink($db);
            $env = array_merge(getenv(), ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => $db]);
            $proc = proc_open([PHP_BINARY, $root . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
            stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($proc);
            self::$pdo = new PDO('sqlite:' . $db);
            self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            register_shutdown_function(fn() => @unlink($db));
        }
        SharedState::usePdo(self::$pdo);
    }

    protected function tearDown(): void
    {
        SharedState::usePdo(null);
    }

    public function testRateLimiterUsesTheDatabaseSoAllContainersSeeTheSameCount(): void
    {
        $this->assertTrue(SharedState::available());
        $a = new RateLimiter();          // "container A"
        $b = new RateLimiter();          // "container B": mesma tabela
        $key = 'login:203.0.113.9';
        $this->assertEquals(1, $a->hit($key));
        $this->assertEquals(2, $b->hit($key));
        $this->assertEquals(3, $a->hit($key));
        $this->assertTrue($b->isTooManyAttempts($key, 3, 60));
        $this->assertFalse($b->isTooManyAttempts($key, 4, 60));
        $this->assertTrue($a->availableIn($key, 60) > 0);
        $b->clear($key);
        $this->assertEquals(0, $a->attempts($key));

        // A chave é gravada com hash (nada de IP em texto no banco).
        $keys = self::$pdo->query('SELECT k FROM shared_state')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($keys as $k) $this->assertFalse(str_contains($k, '203.0.113.9'));
    }

    public function testExpiredWindowResetsTheCounter(): void
    {
        $rl = new RateLimiter();
        $key = 'janela:x';
        SharedState::increment('rl:' . sha1($key), time() - 120);
        SharedState::increment('rl:' . sha1($key), time() - 120);
        $this->assertTrue((new RateLimiter())->attempts($key) === 2);
        $this->assertFalse($rl->isTooManyAttempts($key, 2, 60), 'Janela de 60 s já passou: zera.');
        $this->assertEquals(0, $rl->attempts($key));
    }

    public function testFastSoftPollIsClaimedOncePerIntervalAcrossContainers(): void
    {
        $now = time();
        $this->assertTrue(SharedState::claim('fs-poll:991', 15, $now));
        $this->assertFalse(SharedState::claim('fs-poll:991', 15, $now + 5), 'Outro container dentro dos 15 s: não consulta.');
        $this->assertTrue(SharedState::claim('fs-poll:991', 15, $now + 15));
        $this->assertTrue(SharedState::claim('fs-poll:992', 15, $now + 5), 'Outro Pix tem a própria vez.');

        $this->assertTrue(GatewayFactory::pollDue(993, 15));
        $this->assertFalse(GatewayFactory::pollDue(993, 15));
    }

    public function testOnlyOneContainerRunsTheBackgroundJobs(): void
    {
        $t = time();
        $this->assertTrue(SharedState::lease('jobs-leader-t', 11, 180, $t), 'Primeiro container pega a posse.');
        $this->assertFalse(SharedState::lease('jobs-leader-t', 22, 180, $t + 60), 'Segundo container espera.');
        $this->assertTrue(SharedState::lease('jobs-leader-t', 11, 180, $t + 60), 'O dono renova.');
        $this->assertTrue(SharedState::lease('jobs-leader-t', 11, 180, $t + 60), 'Renovar no mesmo segundo continua valendo.');
        $this->assertFalse(SharedState::lease('jobs-leader-t', 22, 180, $t + 200));
        $this->assertTrue(SharedState::lease('jobs-leader-t', 22, 180, $t + 241), 'Dono parado há mais de 3 min: outro assume.');
        $this->assertFalse(SharedState::lease('jobs-leader-t', 11, 180, $t + 250));
    }

    public function testPauseAndPurge(): void
    {
        SharedState::setTime('fs-429:abc', time() + 20);
        $this->assertTrue(SharedState::time('fs-429:abc') > time());
        SharedState::setTime('velha', time() - 5 * 86400);
        $this->assertGreaterThanOrEqual(1, SharedState::purge(time() - 2 * 86400));
        $this->assertEquals(0, SharedState::time('velha'));
        $this->assertTrue(SharedState::time('fs-429:abc') > time());
    }

    public function testFallsBackToFilesWhenDisabled(): void
    {
        putenv('SHARED_STATE=file');
        SharedState::usePdo(self::$pdo);
        try {
            $this->assertFalse(SharedState::available());
            $dir = sys_get_temp_dir() . '/upscale_rl_fallback_' . getmypid();
            $rl = new RateLimiter($dir);
            $this->assertEquals(1, $rl->hit('k'));
            $this->assertTrue((bool)glob($dir . '/limiter_*.json'));
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        } finally {
            putenv('SHARED_STATE');
        }
    }
}
