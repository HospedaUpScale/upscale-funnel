<?php

namespace Tests\Integration;

use App\Database\Migrator;
use PDO;
use Tests\TestCase;

/**
 * Migração com falha não pode passar despercebida: o migrator para com erro, lista o que ficou
 * pendente (o /api/health.php responde 503 com isso) e a subida do container é interrompida.
 */
class MigrationSafetyTest extends TestCase
{
    private function tmpDir(): string
    {
        $d = sys_get_temp_dir() . '/upscale_migr_' . getmypid() . '_' . bin2hex(random_bytes(3));
        mkdir($d);
        register_shutdown_function(function () use ($d) {
            foreach (glob($d . '/*') ?: [] as $f) @unlink($f);
            @rmdir($d);
        });
        return $d;
    }

    public function testFailedMigrationStopsAndStaysPending(): void
    {
        $dir = $this->tmpDir();
        file_put_contents("$dir/0001_ok.sqlite.sql", 'CREATE TABLE a (id INTEGER PRIMARY KEY);');
        file_put_contents("$dir/0002_broken.sqlite.sql", 'CREATE TABLE b (id INTEGER PRIMARY KEY); THIS IS NOT SQL;');
        file_put_contents("$dir/0003_after.sqlite.sql", 'CREATE TABLE c (id INTEGER PRIMARY KEY);');
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $m = new Migrator($pdo, 'sqlite', $dir);

        $this->assertEquals(['0001_ok.sqlite.sql', '0002_broken.sqlite.sql', '0003_after.sqlite.sql'], $m->pending());
        $failed = false;
        try { $m->run(); } catch (\RuntimeException $e) { $failed = str_contains($e->getMessage(), '0002_broken'); }
        $this->assertTrue($failed, 'Migração quebrada interrompe com erro que diz qual arquivo falhou.');
        $this->assertEquals(['0002_broken.sqlite.sql', '0003_after.sqlite.sql'], $m->pending(), 'A quebrada e as seguintes ficam pendentes.');
        $b = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'b'")->fetchColumn();
        $this->assertEquals(0, (int)$b, 'Nada da migração quebrada fica pela metade (SQLite).');

        file_put_contents("$dir/0002_broken.sqlite.sql", 'CREATE TABLE b (id INTEGER PRIMARY KEY);');
        $this->assertEquals(['0002_broken.sqlite.sql', '0003_after.sqlite.sql'], $m->run(), 'Corrigida, a próxima subida aplica o que faltou.');
        $this->assertEquals([], $m->pending());
    }

    public function testStartScriptStopsWhenMigrationsKeepFailing(): void
    {
        $sh = (string)file_get_contents(__DIR__ . '/../../deploy/start.sh');
        $this->assertStringContains('until php /var/www/html/scripts/migrate.php', $sh);
        $this->assertStringContains('exit 1', $sh, 'Sem migração, o container não sobe.');
        $this->assertStringContains('MIGRATIONS_ALLOW_FAILURE', $sh);
        $this->assertFalse(str_contains($sh, 'O container vai subir mesmo assim'), 'Comportamento antigo removido.');
    }

    public function testHealthReportsPendingMigrations(): void
    {
        ob_start();
        require __DIR__ . '/../../api/health.php';
        $data = json_decode((string)ob_get_clean(), true);
        $this->assertEquals(0, $data['migrations']['pending'] ?? null, 'Banco da suíte está com todas as migrações.');
    }
}
