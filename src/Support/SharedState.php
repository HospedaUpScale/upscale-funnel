<?php
declare(strict_types=1);

namespace App\Support;

use App\Database\Connection;
use PDO;

/**
 * Estado pequeno compartilhado entre containers, no banco (tabela shared_state, migration 0067):
 * contadores do limite de acessos e marcas de tempo (última consulta à FastSoft de cada Pix, pausa
 * depois de HTTP 429). Com vários containers do site, todos enxergam os mesmos valores.
 *
 * Se o banco não estiver disponível (ou SHARED_STATE=file), available() é false e quem usa cai no
 * arquivo local, como antes.
 */
final class SharedState
{
    private static ?PDO $pdo = null;
    private static ?bool $ok = null;

    /** Para testes: usa este banco (null volta ao padrão). */
    public static function usePdo(?PDO $pdo): void
    {
        self::$pdo = $pdo;
        self::$ok = null;
    }

    public static function available(): bool
    {
        if (self::$ok !== null) return self::$ok;
        if (strtolower((string)getenv('SHARED_STATE')) === 'file') return self::$ok = false;
        try {
            self::$pdo = self::$pdo ?? Connection::make();
            self::$pdo->query('SELECT 1 FROM shared_state WHERE 1 = 0');
            return self::$ok = true;
        } catch (\Throwable $e) {
            return self::$ok = false;
        }
    }

    private static function mysql(): bool
    {
        return self::$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** Soma 1 ao contador (atômico). @return array{n:int,a:int,b:int} */
    public static function increment(string $key, ?int $now = null): array
    {
        $now = $now ?? time();
        $sql = self::mysql()
            ? 'INSERT INTO shared_state (k, n, a, b) VALUES (?, 1, ?, ?) ON DUPLICATE KEY UPDATE n = n + 1, b = VALUES(b)'
            : 'INSERT INTO shared_state (k, n, a, b) VALUES (?, 1, ?, ?) ON CONFLICT(k) DO UPDATE SET n = n + 1, b = excluded.b';
        self::$pdo->prepare($sql)->execute([$key, $now, $now]);
        if (random_int(1, 500) === 1) self::purge($now - 2 * 86400);
        return self::get($key) ?? ['n' => 1, 'a' => $now, 'b' => $now];
    }

    /** @return array{n:int,a:int,b:int}|null */
    public static function get(string $key): ?array
    {
        $st = self::$pdo->prepare('SELECT n, a, b FROM shared_state WHERE k = ?');
        $st->execute([$key]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        return $r ? ['n' => (int)$r['n'], 'a' => (int)$r['a'], 'b' => (int)$r['b']] : null;
    }

    public static function delete(string $key): void
    {
        self::$pdo->prepare('DELETE FROM shared_state WHERE k = ?')->execute([$key]);
    }

    /**
     * Reserva a vez: true se a última reserva desta chave tem pelo menos $seconds (ou nunca houve).
     * Atômico entre processos e containers: só um consegue em cada intervalo.
     */
    public static function claim(string $key, int $seconds, ?int $now = null): bool
    {
        $now = $now ?? time();
        $ins = self::mysql()
            ? 'INSERT IGNORE INTO shared_state (k, n, a, b) VALUES (?, 1, ?, ?)'
            : 'INSERT OR IGNORE INTO shared_state (k, n, a, b) VALUES (?, 1, ?, ?)';
        $st = self::$pdo->prepare($ins);
        $st->execute([$key, $now, $now]);
        if ($st->rowCount() === 1) return true;
        $up = self::$pdo->prepare('UPDATE shared_state SET n = n + 1, b = ? WHERE k = ? AND b <= ?');
        $up->execute([$now, $key, $now - $seconds]);
        return $up->rowCount() === 1;
    }

    /**
     * Posse renovável: true se $owner já tem a posse desta chave ou se a posse do outro venceu ($ttl s sem
     * renovar). Usado para que só um container rode as rotinas de fundo (scripts/jobs-leader.php).
     */
    public static function lease(string $key, int $owner, int $ttl, ?int $now = null): bool
    {
        $now = $now ?? time();
        $ins = self::mysql()
            ? 'INSERT IGNORE INTO shared_state (k, n, a, b) VALUES (?, ?, ?, ?)'
            : 'INSERT OR IGNORE INTO shared_state (k, n, a, b) VALUES (?, ?, ?, ?)';
        $st = self::$pdo->prepare($ins);
        $st->execute([$key, $owner, $now, $now]);
        if ($st->rowCount() === 1) return true;
        $up = self::$pdo->prepare('UPDATE shared_state SET n = ?, b = ? WHERE k = ? AND (n = ? OR b <= ?)');
        $up->execute([$owner, $now, $key, $owner, $now - $ttl]);
        if ($up->rowCount() === 1) return true;
        // MySQL não conta linha "alterada" quando os valores são iguais (renovação no mesmo segundo).
        $r = self::get($key);
        return $r !== null && $r['n'] === $owner;
    }

    /** Guarda um horário (unix) na chave, por exemplo "pausado até". */
    public static function setTime(string $key, int $until): void
    {
        $sql = self::mysql()
            ? 'INSERT INTO shared_state (k, n, a, b) VALUES (?, 0, ?, ?) ON DUPLICATE KEY UPDATE b = VALUES(b)'
            : 'INSERT INTO shared_state (k, n, a, b) VALUES (?, 0, ?, ?) ON CONFLICT(k) DO UPDATE SET b = excluded.b';
        self::$pdo->prepare($sql)->execute([$key, time(), $until]);
    }

    public static function time(string $key): int
    {
        return (int)(self::get($key)['b'] ?? 0);
    }

    /** Apaga chaves paradas há mais tempo que $before (unix). */
    public static function purge(int $before): int
    {
        $st = self::$pdo->prepare('DELETE FROM shared_state WHERE b < ?');
        $st->execute([$before]);
        return $st->rowCount();
    }
}
