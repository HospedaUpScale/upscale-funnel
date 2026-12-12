<?php

namespace Tests\Integration;

use PDO;
use Tests\TestCase;

/**
 * Confirmações simultâneas do mesmo Pix (aviso do gateway, consulta da página, conciliação...):
 * vários processos de verdade, cada um com sua conexão, tentando liquidar no mesmo instante.
 * Esperado: uma baixa, um evento pix_paid, uma linha na fila e um aviso à rifa.
 *
 * Roda em SQLite sempre. Com TEST_MYSQL_HOST no ambiente (e TEST_MYSQL_USER/TEST_MYSQL_PASSWORD),
 * roda também em MySQL, num banco descartável criado e apagado pelo próprio teste, depois de
 * aplicar todas as migrações MySQL do zero.
 */
class PaymentConcurrencyTest extends TestCase
{
    private const WORKERS = 8;
    private static array $dbs = [];

    private function root(): string
    {
        return realpath(__DIR__ . '/../..');
    }

    /** @return array<string,array{dsn:string,user:string,pass:string,env:array}> */
    private function databases(): array
    {
        if (self::$dbs) return self::$dbs;
        $sqlite = sys_get_temp_dir() . '/upscale_race_' . getmypid() . '.sqlite';
        @unlink($sqlite);
        register_shutdown_function(fn() => @unlink($sqlite));
        self::$dbs['sqlite'] = ['dsn' => 'sqlite:' . $sqlite, 'user' => '', 'pass' => '',
            'env' => ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => $sqlite]];

        $host = getenv('TEST_MYSQL_HOST');
        if ($host) {
            $user = getenv('TEST_MYSQL_USER') ?: 'root';
            $pass = getenv('TEST_MYSQL_PASSWORD') ?: '';
            $port = getenv('TEST_MYSQL_PORT') ?: '3306';
            $name = 'upscale_race_' . getmypid();
            $admin = new PDO("mysql:host=$host;port=$port", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $admin->exec("DROP DATABASE IF EXISTS `$name`");
            $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
            register_shutdown_function(function () use ($host, $port, $user, $pass, $name) {
                try { (new PDO("mysql:host=$host;port=$port", $user, $pass))->exec("DROP DATABASE IF EXISTS `$name`"); } catch (\Throwable $e) {}
            });
            self::$dbs['mysql'] = ['dsn' => "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", 'user' => $user, 'pass' => $pass,
                'env' => ['DB_DRIVER' => 'mysql', 'DB_HOST' => $host, 'DB_PORT' => $port, 'DB_DATABASE' => $name, 'DB_USERNAME' => $user, 'DB_PASSWORD' => $pass]];
        }

        foreach (self::$dbs as $driver => $db) {
            $proc = proc_open([PHP_BINARY, $this->root() . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root(), array_merge(getenv(), $db['env']));
            $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $code = proc_close($proc);
            if ($code !== 0) throw new \RuntimeException("Migrações falharam em $driver: " . mb_substr($out, -600));
        }
        return self::$dbs;
    }

    private function pdo(array $db): PDO
    {
        $pdo = new PDO($db['dsn'], $db['user'], $db['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        if (str_starts_with($db['dsn'], 'sqlite:')) $pdo->exec('PRAGMA busy_timeout = 10000');
        return $pdo;
    }

    /** Workspace com endereço de retorno, pedido e Pix pendente. @return array{order:int,tx:int} */
    private function pendingPix(PDO $pdo): array
    {
        $slug = 'race-' . bin2hex(random_bytes(4));
        $pdo->prepare("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status, postback_url) VALUES ('merchant', 'Race', ?, ?, ?, 'active', 'https://rifa.example/cb')")
            ->execute([$slug, hash('sha256', $slug . 'a'), hash('sha256', $slug . 'b')]);
        $ws = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO orders (workspace_id, external_order_id, status, total_amount, upsell_amount) VALUES (?, ?, 'pending', 10, 10)")
            ->execute([$ws, 'rifa_' . $slug]);
        $order = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO transactions (order_id, type, status, gateway, amount) VALUES (?, 'upsell_order', 'pending', 'mock', 10)")
            ->execute([$order]);
        return ['order' => $order, 'tx' => (int)$pdo->lastInsertId()];
    }

    /** Dispara os processos ao mesmo tempo. @return array{0:array<int,array>,1:int} [respostas, avisos enviados] */
    private function race(array $db, string $mode, int $txId, int $workers): array
    {
        $sent = tempnam(sys_get_temp_dir(), 'race');
        $start = sprintf('%.6F', microtime(true) + 1.5);
        $env = array_merge(getenv(), ['RACE_DSN' => $db['dsn'], 'RACE_USER' => $db['user'], 'RACE_PASS' => $db['pass']]);
        $procs = [];
        for ($i = 0; $i < $workers; $i++) {
            $p = proc_open([PHP_BINARY, $this->root() . '/tests/Support/race-worker.php', $mode, (string)$txId, $start, $sent],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root(), $env);
            $procs[] = [$p, $pipes];
        }
        $out = [];
        foreach ($procs as [$p, $pipes]) {
            $txt = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            proc_close($p);
            $out[] = json_decode($txt, true) ?? ['error' => trim($txt . ' ' . $err)];
        }
        $n = count(array_filter(explode("\n", (string)file_get_contents($sent))));
        @unlink($sent);
        return [$out, $n];
    }

    private function count(PDO $pdo, string $sql, array $args): int
    {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $n = (int)$st->fetchColumn();
        $st->closeCursor();
        return $n;
    }

    public function testSimultaneousConfirmationsSettleOnce(): void
    {
        foreach ($this->databases() as $driver => $db) {
            $pdo = $this->pdo($db);
            $ids = $this->pendingPix($pdo);
            [$out, $sent] = $this->race($db, 'settle', $ids['tx'], self::WORKERS);

            $errors = array_filter($out, fn($o) => isset($o['error']));
            $this->assertEquals([], array_values($errors), "[$driver] nenhum processo pode quebrar");
            $wins = count(array_filter($out, fn($o) => ($o['settled'] ?? null) === true));
            $this->assertEquals(1, $wins, "[$driver] só um processo liquida");
            $this->assertEquals(1, $sent, "[$driver] um único aviso à rifa");
            $this->assertEquals(1, $this->count($pdo, "SELECT COUNT(*) FROM conversion_events WHERE order_id = ? AND event_name = 'pix_paid'", [$ids['order']]), "[$driver] um pix_paid");
            $this->assertEquals(1, $this->count($pdo, 'SELECT COUNT(*) FROM postback_outbox WHERE order_id = ?', [$ids['order']]), "[$driver] uma linha na fila");
            $this->assertEquals(1, $this->count($pdo, "SELECT COUNT(*) FROM orders WHERE id = ? AND status = 'paid'", [$ids['order']]), "[$driver] pedido pago");
            $this->assertEquals(1, $this->count($pdo, "SELECT COUNT(*) FROM transactions WHERE id = ? AND status = 'paid'", [$ids['tx']]), "[$driver] transação paga");
        }
    }

    public function testSimultaneousRetryWorkersSendOnce(): void
    {
        foreach ($this->databases() as $driver => $db) {
            $pdo = $this->pdo($db);
            $ids = $this->pendingPix($pdo);
            // Baixa gravada, aviso nunca enviado (processo caiu): a linha está na fila e já venceu.
            $tx = $pdo->query('SELECT * FROM transactions WHERE id = ' . $ids['tx'])->fetch();
            $order = $pdo->query('SELECT * FROM orders WHERE id = ' . $ids['order'])->fetch();
            $this->assertTrue(\App\Support\PaymentSettlement::claim($pdo, $order, $tx, 'race'));
            $pdo->prepare('UPDATE postback_outbox SET next_attempt_at = ? WHERE order_id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 5), $ids['order']]);

            [$out, $sent] = $this->race($db, 'due', $ids['tx'], 4);
            $errors = array_filter($out, fn($o) => isset($o['error']));
            $this->assertEquals([], array_values($errors), "[$driver] nenhum processo pode quebrar");
            $this->assertEquals(1, $sent, "[$driver] reenvios simultâneos mandam um aviso só");
            $st = $pdo->prepare('SELECT status FROM postback_outbox WHERE order_id = ?');
            $st->execute([$ids['order']]);
            $this->assertEquals('delivered', $st->fetchColumn(), "[$driver] linha entregue");
            $st->closeCursor();
        }
    }
}
