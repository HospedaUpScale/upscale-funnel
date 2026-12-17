<?php
declare(strict_types=1);

namespace App\Metrics;

use PDO;

/**
 * Leitura das contagens de eventos para as telas: usa o resumo por hora (conversion_events_hourly) onde ele
 * existe e a tabela bruta só no trecho que o resumo ainda não cobre. Assim as visitas antigas continuam
 * aparecendo depois da limpeza do bruto (D-36), e o número do momento não atrasa.
 *
 *   antes do resumo → bruto   |   trecho resumido → resumo   |   última hora resumida em diante → bruto
 */
final class EventCounts
{
    /**
     * Fonte para usar em FROM: linhas com workspace_id, event_name, offer_id, campaign_id, funnel_id, at (UTC) e n.
     * Some com SUM(n). $where usa só essas colunas (sem at/n); $from/$to em UTC, $to exclusivo, null = sem limite.
     * @return array{0:string,1:array}
     */
    public static function source(PDO $pdo, string $where, array $params, ?string $from = null, ?string $to = null): array
    {
        $raw = 'SELECT workspace_id, event_name, COALESCE(offer_id, 0) AS offer_id, COALESCE(campaign_id, 0) AS campaign_id, COALESCE(funnel_id, 0) AS funnel_id, created_at AS at, 1 AS n FROM conversion_events';
        $sum = 'SELECT workspace_id, event_name, offer_id, campaign_id, funnel_id, hour_utc AS at, n FROM conversion_events_hourly';
        $parts = [];
        $all = [];
        $add = function (string $select, string $col, ?string $a, ?string $b) use (&$parts, &$all, $where, $params): void {
            if ($a !== null && $b !== null && $a >= $b) return;
            $parts[] = $select . ' WHERE (' . $where . ')' . ($a !== null ? " AND $col >= ?" : '') . ($b !== null ? " AND $col < ?" : '');
            array_push($all, ...array_values($params), ...array_values(array_filter([$a, $b], fn($v) => $v !== null)));
        };
        [$first, $last] = self::covered($pdo);
        if ($first === null || $first >= $last) {
            $add($raw, 'created_at', $from, $to);
        } else {
            // Trecho do resumo em horas cheias; as pontas quebradas vêm do bruto.
            $a = $from === null || $from <= $first ? $first : self::hour($from, self::cleaned($from) ? 0 : 1);
            $b = $to === null || $to >= $last ? $last : self::hour($to, self::cleaned($to) ? 1 : 0);
            if ($a >= $b) {
                $add($raw, 'created_at', $from, $to);
            } else {
                if ($from === null || $from < $a) $add($raw, 'created_at', $from, $a);
                $add($sum, 'hour_utc', $a, $b);
                if ($to === null || $to > $b) $add($raw, 'created_at', $b, $to);
            }
        }
        if (!$parts) return ['(' . $raw . ' WHERE 1 = 0)', []];
        return ['(' . implode(' UNION ALL ', $parts) . ')', $all];
    }

    /** Total de um tipo de evento de um cliente no intervalo. */
    public static function total(PDO $pdo, int $workspaceId, string $event, string $from, string $to): int
    {
        [$src, $p] = self::source($pdo, 'workspace_id = ? AND event_name = ?', [$workspaceId, $event], $from, $to);
        $st = $pdo->prepare("SELECT COALESCE(SUM(n), 0) FROM $src ev");
        $st->execute($p);
        return (int)$st->fetchColumn();
    }

    /** Primeira e última hora do resumo. A última pode estar pela metade, por isso sai do bruto. */
    private static function covered(PDO $pdo): array
    {
        try {
            $r = $pdo->query('SELECT MIN(hour_utc) AS a, MAX(hour_utc) AS b FROM conversion_events_hourly')->fetch(PDO::FETCH_ASSOC);
            return [$r['a'] ?? null, $r['b'] ?? null];
        } catch (\PDOException $e) {
            return [null, null]; // banco sem a migração 0068: só o bruto
        }
    }

    /** Data em que o bruto pode já ter sido apagado: ali a hora quebrada conta inteira pelo resumo. */
    private static function cleaned(string $utc): bool
    {
        return $utc < gmdate('Y-m-d H:i:s', time() - EventRollup::MIN_KEEP_DAYS * 86400);
    }

    /** Hora cheia do instante; $up = 1 arredonda para cima quando há minutos. */
    private static function hour(string $utc, int $up): string
    {
        $h = substr(str_replace('T', ' ', $utc), 0, 13) . ':00:00';
        return $up && $h < $utc ? gmdate('Y-m-d H:00:00', strtotime($h . ' UTC') + 3600) : $h;
    }
}
