<?php
// upScale — Resumo por hora dos eventos de visita/funil (conversion_events → conversion_events_hourly).
// Roda a cada 10 minutos nas rotinas de fundo (deploy/jobs.sh), refazendo as últimas 3 horas (na primeira vez, todo o histórico).
// Limpeza do bruto de visitas (D-36): só com EVENTS_RAW_KEEP_DAYS (90 em produção, mínimo 45) e --cleanup.
// Uso manual: php scripts/events-rollup.php [--from=AAAA-MM-DD] [--to=AAAA-MM-DD] [--cleanup]

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use App\Database\Connection;
use App\Metrics\EventRollup;

$lock = fopen(sys_get_temp_dir() . '/upscale-events-rollup.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);

$opts = getopt('', ['from:', 'to:', 'cleanup']);
$pdo = Connection::make();
$day = fn($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d) ? $d . ' 00:00:00' : null;
$from = isset($opts['from']) ? $day($opts['from']) : gmdate('Y-m-d H:00:00', time() - 3 * 3600);
$to = isset($opts['to']) ? $day($opts['to']) : gmdate('Y-m-d H:00:00', time() + 3600);
if (!$from || !$to) { fwrite(STDERR, "Datas inválidas (use AAAA-MM-DD).\n"); exit(1); }

$rows = isset($opts['from']) || isset($opts['to']) ? EventRollup::rollupRange($pdo, $from, $to) : EventRollup::runRecent($pdo);
$deleted = 0;
if (isset($opts['cleanup'])) {
    $keep = (int)(getenv('EVENTS_RAW_KEEP_DAYS') ?: 0);
    $deleted = EventRollup::cleanup($pdo, $keep);
}
if (isset($opts['from']) || $deleted > 0) {
    echo gmdate('c') . " eventos: linhas_resumo=$rows brutos_apagados=$deleted\n";
}
