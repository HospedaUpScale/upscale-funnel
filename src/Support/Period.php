<?php
declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Período escolhido no filtro padrão do painel (hub/v2): atalhos (hoje, 7d, 30d, 90d),
 * um mês inteiro (?period=month&month=YYYY-MM) ou datas livres (?period=custom&from=&to=).
 * Sempre em dias de Brasília, nunca depois de hoje e no máximo 366 dias.
 */
final class Period
{
    public const TZ = 'America/Sao_Paulo';
    public const PRESETS = ['today' => 1, '7d' => 7, '30d' => 30, '90d' => 90];
    private const ALIASES = ['hoje' => 'today'];
    private const MAX_DAYS = 366;
    private const MONTHS = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

    /**
     * @param array<string,mixed> $in  period, month, from, to
     * @return array{key:string, from:string, to:string, days:int, label:string, today:string, ends_today:bool, preset:?int}
     */
    public static function resolve(array $in, string $default = '7d', ?DateTimeImmutable $now = null): array
    {
        $now = $now ?? new DateTimeImmutable('now', new DateTimeZone(self::TZ));
        $today = $now->format('Y-m-d');
        $key = (string)($in['period'] ?? '');
        $key = self::ALIASES[$key] ?? $key;
        $from = $to = null;
        $label = '';

        if ($key === 'month') {
            $m = (string)($in['month'] ?? '');
            if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $m, $mm)) $m = $now->format('Y-m');
            $first = new DateTimeImmutable($m . '-01', new DateTimeZone(self::TZ));
            $from = $first->format('Y-m-d');
            $to = $first->modify('last day of this month')->format('Y-m-d');
            $label = ucfirst(self::MONTHS[(int)$first->format('n') - 1]) . ' de ' . $first->format('Y');
        } elseif ($key === 'custom' && self::isDate($in['from'] ?? null) && self::isDate($in['to'] ?? null)) {
            $from = (string)$in['from']; $to = (string)$in['to'];
            if ($from > $to) [$from, $to] = [$to, $from];
        } else {
            if (!isset(self::PRESETS[$key])) $key = isset(self::PRESETS[$default]) ? $default : '7d';
            $n = self::PRESETS[$key];
            $from = $now->modify('-' . ($n - 1) . ' days')->format('Y-m-d');
            $to = $today;
            $label = $key === 'today' ? 'Hoje' : 'Últimos ' . $n . ' dias';
        }

        if ($to > $today) $to = $today;
        if ($from > $to) $from = $to;
        $days = self::diff($from, $to) + 1;
        if ($days > self::MAX_DAYS) { $from = (new DateTimeImmutable($to))->modify('-' . (self::MAX_DAYS - 1) . ' days')->format('Y-m-d'); $days = self::MAX_DAYS; }
        if ($label === '') $label = self::fmt($from) . ' a ' . self::fmt($to);

        return [
            'key' => $key, 'from' => $from, 'to' => $to, 'days' => $days, 'label' => $label,
            'today' => $today, 'ends_today' => $to === $today,
            'preset' => self::PRESETS[$key] ?? null,
        ];
    }

    /** Intervalo anterior do mesmo tamanho: [from, to]. */
    public static function previous(array $p): array
    {
        $to = (new DateTimeImmutable($p['from']))->modify('-1 day');
        return [$to->modify('-' . ($p['days'] - 1) . ' days')->format('Y-m-d'), $to->format('Y-m-d')];
    }

    public static function isDate($v): bool
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4));
    }

    private static function diff(string $a, string $b): int
    {
        return (int)(new DateTimeImmutable($a))->diff(new DateTimeImmutable($b))->days;
    }

    private static function fmt(string $d): string
    {
        return substr($d, 8, 2) . '/' . substr($d, 5, 2) . (substr($d, 0, 4) !== date('Y') ? '/' . substr($d, 0, 4) : '');
    }
}
