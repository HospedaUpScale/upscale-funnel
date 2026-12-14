<?php
declare(strict_types=1);

namespace App\Metrics;

use PDO;

/**
 * Resumo por hora (UTC) de conversion_events em conversion_events_hourly (migration 0068), e limpeza
 * opcional dos eventos brutos de visita.
 *
 * Resumo: refaz as horas da janela pedida (apaga e regrava), então rodar de novo dá o mesmo resultado.
 *
 * Limpeza: DESLIGADA por padrão. Só apaga com EVENTS_RAW_KEEP_DAYS definido (mínimo 45, para não
 * afetar o recálculo de 30 dias do painel), só os tipos de visita (CLEANABLE) e só horas já resumidas.
 * Antes de ligar, os relatórios que contam visitas direto da tabela bruta (contagem total em
 * api/admin/metrics.php, FunnelStats, ClientStats) precisam ler o resumo para o período apagado.
 * Decisão pendente: registro de decisões, P-11.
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
                $ins->execute([(int)$r['workspace_id'], str_replace('T', ' ', (string)$r['h']) . ':00:00', (string)$r['event_name'],
                    (int)$r['offer_id'], (int)$r['campaign_id'], (int)$r['funnel_id'], (int)$r['n']]);
                $rows++;
            }
            if ($own) $pdo->commit();
            return $rows;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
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
        self::rollup($pdo, (string)$oldest, $cut);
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
