<?php

namespace App\Metrics;

use App\Billing\Billing;
use App\Billing\SalesLedger;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Soma os números de cada cliente por dia e por hora (Brasília) e grava em
 * metrics_daily / metrics_hourly. Mesmas definições do painel atual:
 *  - vendas da rifa: order_access_tokens pagos, uma por pedido da rifa (SalesLedger)
 *  - faturamento das páginas e Pix pagos: orders pagas (upsell, downsell, live), sem Pix simulado (SalesLedger)
 *  - receita da agência: Billing::commission(faturamento das páginas, % do cliente; padrão 10%)
 *  - ofertas vistas e Pix gerados: conversion_events 'view' e 'pix_generated' (api/admin/metrics.php)
 *  - taxa de aceite: Pix pagos / vendas da rifa (buyers_converted_pct de api/admin/revenue.php)
 *
 * Idempotente: cada execução apaga e regrava os dias do intervalo, então rodar de novo
 * dá o mesmo resultado. O cron normal recalcula hoje e ontem; o backfill vai em blocos de 7 dias.
 */
class Aggregator
{
    public const HOURLY_KEEP_DAYS = 40;
    public const RUNS_KEEP_DAYS = 7;
    private const CHUNK_DAYS = 7;
    private const FIELDS = ['raffle_sales', 'raffle_revenue', 'offer_views', 'pix_generated', 'pix_paid', 'pages_revenue', 'agency_revenue'];

    private DateTimeZone $tz;
    private DateTimeZone $utc;

    public function __construct(private PDO $pdo, private ?DateTimeImmutable $now = null)
    {
        $this->tz = new DateTimeZone(SalesLedger::TZ);
        $this->utc = new DateTimeZone('UTC');
        $this->now = ($now ?? new DateTimeImmutable('now'))->setTimezone($this->tz);
    }

    public function today(): string
    {
        return $this->now->format('Y-m-d');
    }

    /** Execução do cron: hoje e ontem. */
    public function runRecent(): array
    {
        $today = $this->today();
        return $this->run((new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d'), $today, 'cron');
    }

    /** Recalcula os últimos N dias (hoje incluso). */
    public function backfill(int $days): array
    {
        $days = max(1, min(400, $days));
        $today = $this->today();
        return $this->run((new DateTimeImmutable($today))->modify('-' . ($days - 1) . ' days')->format('Y-m-d'), $today, 'backfill');
    }

    /**
     * Recalcula [from, to] (dias de Brasília) e registra a execução em metrics_runs.
     * @return array{from:string,to:string,rows_daily:int,rows_hourly:int,duration_ms:int}
     */
    public function run(string $from, string $to, string $mode = 'cron'): array
    {
        $from = SalesLedger::cleanDate($from);
        $to = SalesLedger::cleanDate($to);
        if ($from > $to) [$from, $to] = [$to, $from];
        $t0 = microtime(true);
        $runId = $this->startRun($mode, $from, $to);
        $totals = ['rows_daily' => 0, 'rows_hourly' => 0, 'last_raffle_at' => null, 'last_page_sale_at' => null];
        try {
            $plans = $this->plansByWorkspace();
            for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+' . self::CHUNK_DAYS . ' days')) {
                $chunkTo = min($to, $d->modify('+' . (self::CHUNK_DAYS - 1) . ' days')->format('Y-m-d'));
                $r = $this->runChunk($d->format('Y-m-d'), $chunkTo, $plans);
                $totals['rows_daily'] += $r['rows_daily'];
                $totals['rows_hourly'] += $r['rows_hourly'];
                foreach (['last_raffle_at', 'last_page_sale_at'] as $k) {
                    if ($r[$k] !== null && ($totals[$k] === null || $r[$k] > $totals[$k])) $totals[$k] = $r[$k];
                }
            }
            $this->prune();
            $ms = (int)round((microtime(true) - $t0) * 1000);
            $this->finishRun($runId, $totals, $ms, null);
        } catch (\Throwable $e) {
            $this->finishRun($runId, $totals, (int)round((microtime(true) - $t0) * 1000), $e->getMessage());
            throw $e;
        }
        return ['from' => $from, 'to' => $to, 'rows_daily' => $totals['rows_daily'], 'rows_hourly' => $totals['rows_hourly'], 'duration_ms' => $ms];
    }

    /** Calcula os números em memória (sem gravar). Público para os testes. */
    public function compute(string $from, string $to, array $plans = []): array
    {
        [$startUtc, $endUtc] = SalesLedger::utcBounds($from, $to);
        $hourly = [];   // [ws][day][hour] => fields
        $last = ['last_raffle_at' => null, 'last_page_sale_at' => null];
        $add = function (int $ws, string $day, int $hour, string $field, float $v) use (&$hourly): void {
            if (!isset($hourly[$ws][$day][$hour])) $hourly[$ws][$day][$hour] = array_fill_keys(self::FIELDS, 0);
            $hourly[$ws][$day][$hour][$field] += $v;
        };

        // 1. Vendas da rifa (mesma regra do SalesLedger: uma por pedido da rifa).
        try {
            $st = $this->pdo->prepare('SELECT workspace_id, external_order_id, base_amount, created_at FROM order_access_tokens
                WHERE is_paid = 1 AND created_at >= ? AND created_at < ? ORDER BY id ASC');
            $st->execute([$startUtc, $endUtc]);
            $seen = [];
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                $ext = (string)($r['external_order_id'] ?? '');
                $key = $r['workspace_id'] . '|' . $ext;
                if ($ext !== '' && isset($seen[$key])) continue;
                $seen[$key] = true;
                [$day, $hour] = $this->local((string)$r['created_at']);
                $add((int)$r['workspace_id'], $day, $hour, 'raffle_sales', 1);
                $add((int)$r['workspace_id'], $day, $hour, 'raffle_revenue', round((float)$r['base_amount'], 2));
                if ($last['last_raffle_at'] === null || $r['created_at'] > $last['last_raffle_at']) $last['last_raffle_at'] = (string)$r['created_at'];
            }
        } catch (\PDOException $e) {
            // Banco sem a tabela da rifa: segue só com as páginas.
        }

        // 2. Vendas das páginas (upsell, downsell, live), sem Pix simulado.
        $st = $this->pdo->prepare("SELECT id, workspace_id, upsell_amount, total_amount, paid_at, created_at FROM orders
            WHERE status = 'paid' AND COALESCE(paid_at, created_at) >= ? AND COALESCE(paid_at, created_at) < ? ORDER BY id ASC");
        $st->execute([$startUtc, $endUtc]);
        $orders = $st->fetchAll(PDO::FETCH_ASSOC);
        $testIds = SalesLedger::testOrderIds($this->pdo, array_map(fn($o) => (int)$o['id'], $orders));
        foreach ($orders as $o) {
            if (isset($testIds[(int)$o['id']])) continue;
            $amount = (float)$o['upsell_amount'] > 0 ? (float)$o['upsell_amount'] : (float)$o['total_amount'];
            $at = (string)($o['paid_at'] ?: $o['created_at']);
            [$day, $hour] = $this->local($at);
            $add((int)$o['workspace_id'], $day, $hour, 'pix_paid', 1);
            $add((int)$o['workspace_id'], $day, $hour, 'pages_revenue', round($amount, 2));
            if ($last['last_page_sale_at'] === null || $at > $last['last_page_sale_at']) $last['last_page_sale_at'] = $at;
        }

        // 3. Ofertas vistas e Pix gerados, já somados por hora UTC no banco (pode ser muita linha).
        try {
            $st = $this->pdo->prepare("SELECT workspace_id, event_name, SUBSTR(created_at, 1, 13) AS h, COUNT(*) AS n FROM conversion_events
                WHERE event_name IN ('view', 'pix_generated') AND created_at >= ? AND created_at < ?
                GROUP BY workspace_id, event_name, SUBSTR(created_at, 1, 13)");
            $st->execute([$startUtc, $endUtc]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                [$day, $hour] = $this->local(str_replace('T', ' ', (string)$r['h']) . ':00:00');
                $add((int)$r['workspace_id'], $day, $hour, $r['event_name'] === 'view' ? 'offer_views' : 'pix_generated', (int)$r['n']);
            }
        } catch (\PDOException $e) {
        }

        // 4. Comissão da agência por hora e total por dia.
        $daily = [];
        foreach ($hourly as $ws => &$days) {
            $plan = $plans[$ws] ?? null; // sem plano cadastrado: estimativa 0, a tela mostra "sem plano" (D-31)
            $pct = (float)($plan['commission_pct'] ?? 0);
            $estimate = fn(array $f): float => Billing::estimate($plan, (float)$f['pages_revenue'], (int)$f['pix_paid'], (float)$f['raffle_revenue'], (int)$f['raffle_sales']) ?? 0.0;
            ksort($days);
            foreach ($days as $day => &$hours) {
                ksort($hours);
                $sum = array_fill_keys(self::FIELDS, 0);
                foreach ($hours as &$h) {
                    $h['raffle_revenue'] = round($h['raffle_revenue'], 2);
                    $h['pages_revenue'] = round($h['pages_revenue'], 2);
                    $h['agency_revenue'] = $estimate($h);
                    foreach (self::FIELDS as $f) $sum[$f] += $h[$f];
                }
                unset($h);
                $sum['raffle_revenue'] = round($sum['raffle_revenue'], 2);
                $sum['pages_revenue'] = round($sum['pages_revenue'], 2);
                // A comissão do dia é calculada sobre o total do dia (como a fatura), não somando as horas.
                $sum['agency_revenue'] = $estimate($sum);
                $sum['commission_pct'] = $pct;
                $sum['accept_rate'] = SalesLedger::pct((float)$sum['pix_paid'], (float)$sum['raffle_sales']);
                $daily[$ws][$day] = $sum;
            }
            unset($hours);
        }
        unset($days);
        return ['daily' => $daily, 'hourly' => $hourly] + $last;
    }

    private function runChunk(string $from, string $to, array $plans): array
    {
        $data = $this->compute($from, $to, $plans);
        $nowUtc = (new DateTimeImmutable('now', $this->utc))->format('Y-m-d H:i:s');
        $rowsD = 0;
        $rowsH = 0;
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM metrics_daily WHERE day >= ? AND day <= ?')->execute([$from, $to]);
            $this->pdo->prepare('DELETE FROM metrics_hourly WHERE day >= ? AND day <= ?')->execute([$from, $to]);
            $insD = $this->pdo->prepare('INSERT INTO metrics_daily (workspace_id, day, raffle_sales, raffle_revenue, offer_views, pix_generated, pix_paid,
                pages_revenue, agency_revenue, commission_pct, accept_rate, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $insH = $this->pdo->prepare('INSERT INTO metrics_hourly (workspace_id, day, hour, raffle_sales, raffle_revenue, offer_views, pix_generated,
                pix_paid, pages_revenue, agency_revenue) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($data['daily'] as $ws => $days) {
                foreach ($days as $day => $s) {
                    if ($day < $from || $day > $to) continue;
                    $insD->execute([$ws, $day, (int)$s['raffle_sales'], $s['raffle_revenue'], (int)$s['offer_views'], (int)$s['pix_generated'],
                        (int)$s['pix_paid'], $s['pages_revenue'], $s['agency_revenue'], $s['commission_pct'], $s['accept_rate'], $nowUtc]);
                    $rowsD++;
                    foreach ($data['hourly'][$ws][$day] as $hour => $h) {
                        $insH->execute([$ws, $day, $hour, (int)$h['raffle_sales'], $h['raffle_revenue'], (int)$h['offer_views'], (int)$h['pix_generated'],
                            (int)$h['pix_paid'], $h['pages_revenue'], $h['agency_revenue']]);
                        $rowsH++;
                    }
                }
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
        return ['rows_daily' => $rowsD, 'rows_hourly' => $rowsH, 'last_raffle_at' => $data['last_raffle_at'], 'last_page_sale_at' => $data['last_page_sale_at']];
    }

    /** Plano de cobrança de cada cliente (cadastro do financeiro); sem cadastro não entra na lista. */
    private function plansByWorkspace(): array
    {
        try {
            return Billing::accounts($this->pdo);
        } catch (\PDOException $e) {
            return [];
        }
    }

    /** Horário gravado em UTC → [dia, hora] de Brasília. */
    private function local(string $utc): array
    {
        try {
            $d = (new DateTimeImmutable($utc, $this->utc))->setTimezone($this->tz);
            return [$d->format('Y-m-d'), (int)$d->format('G')];
        } catch (\Exception $e) {
            return [substr($utc, 0, 10), (int)substr($utc, 11, 2)];
        }
    }

    private function prune(): void
    {
        $limit = (new DateTimeImmutable($this->today()))->modify('-' . self::HOURLY_KEEP_DAYS . ' days')->format('Y-m-d');
        $this->pdo->prepare('DELETE FROM metrics_hourly WHERE day < ?')->execute([$limit]);
        $runs = (new DateTimeImmutable('now', $this->utc))->modify('-' . self::RUNS_KEEP_DAYS . ' days')->format('Y-m-d H:i:s');
        $this->pdo->prepare('DELETE FROM metrics_runs WHERE started_at < ?')->execute([$runs]);
    }

    private function startRun(string $mode, string $from, string $to): ?int
    {
        try {
            $this->pdo->prepare('INSERT INTO metrics_runs (mode, from_day, to_day, started_at) VALUES (?, ?, ?, ?)')
                ->execute([$mode, $from, $to, (new DateTimeImmutable('now', $this->utc))->format('Y-m-d H:i:s')]);
            return (int)$this->pdo->lastInsertId();
        } catch (\PDOException $e) {
            return null;
        }
    }

    private function finishRun(?int $id, array $t, int $ms, ?string $error): void
    {
        if (!$id) return;
        try {
            // Sem venda no intervalo: mantém a última conhecida da execução anterior.
            $prev = $this->pdo->query('SELECT last_raffle_at, last_page_sale_at FROM metrics_runs WHERE id < ' . $id . ' AND error IS NULL ORDER BY id DESC LIMIT 1')
                ->fetch(PDO::FETCH_ASSOC) ?: [];
            foreach (['last_raffle_at', 'last_page_sale_at'] as $k) {
                if (!empty($prev[$k]) && ($t[$k] === null || $prev[$k] > $t[$k])) $t[$k] = $prev[$k];
            }
            $this->pdo->prepare('UPDATE metrics_runs SET rows_daily = ?, rows_hourly = ?, duration_ms = ?, last_raffle_at = ?, last_page_sale_at = ?,
                error = ?, finished_at = ? WHERE id = ?')
                ->execute([$t['rows_daily'], $t['rows_hourly'], $ms, $t['last_raffle_at'], $t['last_page_sale_at'],
                    $error !== null ? mb_substr($error, 0, 480) : null, (new DateTimeImmutable('now', $this->utc))->format('Y-m-d H:i:s'), $id]);
        } catch (\PDOException $e) {
        }
    }
}
