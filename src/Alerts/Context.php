<?php

namespace App\Alerts;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * O que cada regra recebe numa rodada: banco, "agora" (UTC), configuração, o estado salvo da
 * regra (ex.: rodízio das páginas) e o verificador HTTP (trocável nos testes).
 * Datas do banco são gravadas em UTC (CURRENT_TIMESTAMP), por isso as janelas usam UTC.
 */
class Context
{
    public const LOCAL_TZ = 'America/Sao_Paulo';

    /** @var array<string, bool> */
    private array $tables = [];
    /** @var array<string, string[]> */
    private array $cols = [];
    private ?array $workspaces = null;
    /** Estado da regra que está rodando (o motor lê antes e grava depois). */
    public array $state = [];
    /** @var callable(string $url, int $timeout): int */
    private $http;

    public function __construct(
        public readonly PDO $pdo,
        public readonly DateTimeImmutable $now,
        public readonly array $config = [],
        ?callable $http = null
    ) {
        $this->http = $http ?? [self::class, 'httpStatus'];
    }

    public function driver(): string
    {
        return (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /** Horário UTC deslocado em segundos a partir de agora, no formato do banco. */
    public function utc(int $offsetSeconds = 0): string
    {
        return $this->now->modify(($offsetSeconds >= 0 ? '+' : '') . $offsetSeconds . ' seconds')->format('Y-m-d H:i:s');
    }

    public function ts(): int
    {
        return $this->now->getTimestamp();
    }

    /** Dia de hoje no horário de Brasília (Y-m-d). */
    public function localToday(): DateTimeImmutable
    {
        return $this->now->setTimezone(new DateTimeZone(self::LOCAL_TZ))->setTime(0, 0);
    }

    public function tableExists(string $table): bool
    {
        if (array_key_exists($table, $this->tables)) return $this->tables[$table];
        try {
            if ($this->driver() === 'mysql') {
                $st = $this->pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
            } else {
                $st = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1");
            }
            $st->execute([$table]);
            $ok = (bool)$st->fetchColumn();
        } catch (\Throwable $e) {
            $ok = false;
        }
        return $this->tables[$table] = $ok;
    }

    /** @return string[] colunas da tabela (vazio se não existir) */
    public function columns(string $table): array
    {
        if (isset($this->cols[$table])) return $this->cols[$table];
        $out = [];
        if ($this->tableExists($table)) {
            try {
                if ($this->driver() === 'mysql') {
                    $st = $this->pdo->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?');
                    $st->execute([$table]);
                    $out = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
                } elseif (preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                    foreach ($this->pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC) as $c) $out[] = (string)$c['name'];
                }
            } catch (\Throwable $e) {
                $out = [];
            }
        }
        return $this->cols[$table] = array_map('strtolower', $out);
    }

    public function hasColumn(string $table, string $column): bool
    {
        return in_array(strtolower($column), $this->columns($table), true);
    }

    /** Primeira coluna da lista que existe na tabela (ou null). */
    public function firstColumn(string $table, array $candidates): ?string
    {
        foreach ($candidates as $c) if ($this->hasColumn($table, $c)) return $c;
        return null;
    }

    /**
     * Clientes ativos (workspaces do tipo merchant).
     * @return array<int, array{name: string, created_at: ?string}>
     */
    public function workspaces(): array
    {
        if ($this->workspaces !== null) return $this->workspaces;
        $this->workspaces = [];
        $st = $this->pdo->query("SELECT id, name, created_at FROM workspaces WHERE type = 'merchant' AND status = 'active' ORDER BY id");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $w) {
            $this->workspaces[(int)$w['id']] = ['name' => (string)$w['name'], 'created_at' => $w['created_at'] ?? null];
        }
        return $this->workspaces;
    }

    /** Status HTTP de uma URL (0 = não respondeu). */
    public function http(string $url, int $timeout): int
    {
        return (int)call_user_func($this->http, $url, $timeout);
    }

    /** Checagem leve: HEAD sem seguir redirecionamento, tempo curto. Redirecionar = no ar. */
    public static function httpStatus(string $url, int $timeout): int
    {
        if (!function_exists('curl_init')) return -1; // sem curl: não dá para checar (o motor ignora)
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_NOBODY         => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => max(1, min($timeout, 5)),
            CURLOPT_TIMEOUT        => max(1, $timeout),
            CURLOPT_USERAGENT      => 'upScale-Alertas/1.0 (checagem de pagina)',
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $code;
    }
}
