<?php
declare(strict_types=1);

namespace App\Metrics;

use PDO;

/**
 * Resumo por hora (UTC) de conversion_events em conversion_events_hourly (migration 0068), e limpeza
 * opcional dos eventos brutos de visita.
 *
 * Resumo: refaz as horas da janela pedida (apaga e regrava), então rodar de novo dá o mesmo resultado.
 * Nas visitas (CLEANABLE) o resumo nunca diminui: se o bruto daquela hora já saiu (ou saiu em parte), vale
 * o número que já estava resumido.
 *
 * Limpeza (decisão D-36): 90 dias de detalhe e o resumo para sempre. Só roda com EVENTS_RAW_KEEP_DAYS
 * definido (90 em produção; mínimo aceito 45), só nos tipos de visita e só em horas já resumidas.
 * As telas leem por EventCounts, que junta o resumo com o trecho recente do bruto.
 */
final class EventRollup
{
    /** Tipos de evento de alto volume que podem ter o bruto apagado depois de resumidos. */
    public const CLEANABLE = ['view', 'page_view'];
    public const MIN_KEEP_DAYS = 45;

    /** Refaz o resumo das horas entre $fromUtc (inclusive) e $toUtc (exclusive), alinhadas na hora. */
    public static function rollup(PDO $pdo, string $fromUtc, string $toUtc): int
    {
        $from = substr($fromUtc, 0, 13) . ':00:00';
        $to = substr($toUtc, 0, 13) . ':00:00';
        if ($from >= $to) return 0;
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $cleanable = "'" . implode("', '", self::CLEANABLE) . "'";
            $st = $pdo->prepare("SELECT workspace_id, hour_utc, event_name, offer_id, campaign_id, funnel_id, n FROM conversion_events_hourly
                WHERE hour_utc >= ? AND hour_utc < ? AND event_name IN ($cleanable)");
            $st->execute([$from, $to]);
            $kept = [];
            foreach ($st->fetchAll(PDO::FETCH_NUM) as $k) $kept[implode('|', array_slice($k, 0, 6))] = $k;
            $pdo->prepare('DELETE FROM conversion_events_hourly WHERE hour_utc >= ? AND hour_utc < ?')->execute([$from, $to]);
            $st = $pdo->prepare("SELECT workspace_id, SUBSTR(created_at, 1, 13) AS h, event_name,
                    COALESCE(offer_id, 0) AS offer_id, COALESCE(campaign_id, 0) AS campaign_id, COALESCE(funnel_id, 0) AS funnel_id, COUNT(*) AS n
                FROM conversion_events WHERE created_at >= ? AND created_at < ?
                GROUP BY workspace_id, SUBSTR(created_at, 1, 13), event_name, COALESCE(offer_id, 0), COALESCE(campaign_id, 0), COALESCE(funnel_id, 0)");
            $st->execute([$from, $to]);
            $ins = $pdo->prepare('INSERT INTO conversion_events_hourly (workspace_id, hour_utc, event_name, offer_id, campaign_id, funnel_id, n)
                VALUES (?, ?, ?, ?, ?, ?, ?)');
            $rows = 0;
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                $row = [(int)$r['workspace_id'], str_replace('T', ' ', (string)$r['h']) . ':00:00', (string)$r['event_name'],
                    (int)$r['offer_id'], (int)$r['campaign_id'], (int)$r['funnel_id'], (int)$r['n']];
                $key = implode('|', array_slice($row, 0, 6));
                if (isset($kept[$key])) {
                    $row[6] = max($row[6], (int)$kept[$key][6]);
                    unset($kept[$key]);
                }
                $ins->execute($row);
                $rows++;
            }
            foreach ($kept as $row) { // visita cujo bruto já foi apagado
                $ins->execute($row);
                $rows++;
            }
            if ($own) $pdo->commit();
            return $rows;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** Resume um intervalo em blocos de 1 dia (não segura o banco). $backwards: do mais novo para o mais antigo. */
    public static function rollupRange(PDO $pdo, string $fromUtc, string $toUtc, bool $backwards = false): int
    {
        $from = strtotime(substr($fromUtc, 0, 13) . ':00:00 UTC');
        $to = strtotime(substr($toUtc, 0, 13) . ':00:00 UTC');
        $blocks = [];
        for ($t = $from; $t < $to; $t += 86400) $blocks[] = [$t, min($t + 86400, $to)];
        $rows = 0;
        foreach ($backwards ? array_reverse($blocks) : $blocks as [$a, $b]) $rows += self::rollup($pdo, gmdate('Y-m-d H:i:s', $a), gmdate('Y-m-d H:i:s', $b));
        return $rows;
    }

    /**
     * Execução de rotina: refaz as últimas 3 horas, recupera o que ficou para trás se a rotina parou e,
     * na primeira vez, resume todo o histórico. A ordem dos blocos mantém o trecho resumido sem buracos,
     * que é o que EventCounts espera.
     */
    public static function runRecent(PDO $pdo, ?int $now = null): int
    {
        $now = $now ?? time();
        $to = gmdate('Y-m-d H:00:00', $now + 3600);
        $from = gmdate('Y-m-d H:00:00', $now - 3 * 3600);
        $last = $pdo->query('SELECT MAX(hour_utc) FROM conversion_events_hourly')->fetchColumn();
        $rows = self::rollupRange($pdo, $last && $last < $from ? (string)$last : $from, $to);
        $first = (string)($pdo->query('SELECT MIN(hour_utc) FROM conversion_events_hourly')->fetchColumn() ?: $from);
        $oldest = $pdo->query('SELECT MIN(created_at) FROM conversion_events')->fetchColumn();
        if ($oldest && substr((string)$oldest, 0, 13) < substr($first, 0, 13)) $rows += self::rollupRange($pdo, (string)$oldest, $first, true);
        return $rows;
    }

    /**
     * Apaga eventos brutos de visita (CLEANABLE) anteriores a $keepDays dias, em lotes, só nas horas que
     * já estão no resumo. Devolve quantos apagou. $keepDays abaixo do mínimo: não apaga nada.
     */
    public static function cleanup(PDO $pdo, int $keepDays, ?int $now = null, int $batch = 5000, int $maxBatches = 40): int
    {
        if ($keepDays < self::MIN_KEEP_DAYS) return 0;
        $cut = gmdate('Y-m-d H:00:00', ($now ?? time()) - $keepDays * 86400);
        // Garante que as horas a apagar estão resumidas: refaz o resumo do trecho mais antigo ainda bruto.
        $oldest = $pdo->query("SELECT MIN(created_at) FROM conversion_events WHERE event_name IN ('view', 'page_view')")->fetchColumn();
        if (!$oldest || $oldest >= $cut) return 0;
        self::rollupRange($pdo, (string)$oldest, $cut);
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $sql = $mysql
            ? "DELETE FROM conversion_events WHERE event_name IN ('view', 'page_view') AND created_at < ? LIMIT $batch"
            : "DELETE FROM conversion_events WHERE id IN (SELECT id FROM conversion_events WHERE event_name IN ('view', 'page_view') AND created_at < ? LIMIT $batch)";
        $del = $pdo->prepare($sql);
        $total = 0;
        for ($i = 0; $i < $maxBatches; $i++) {
            $del->execute([$cut]);
            $n = $del->rowCount();
            $total += $n;
            if ($n < $batch) break;
        }
        return $total;
    }
}
