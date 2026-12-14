<?php
// upScale — Conciliação diária (plano 1.7): pago × entregue à rifa × comissão estimada, por cliente.
// Roda 1x por dia (deploy/start.sh, 04:00 UTC = 01:00 Brasília) para o dia anterior de Brasília.
// Divergências vão para a Central de erros (tipo "reconciliation"). Só lê pagamentos.
// Uso manual: php scripts/reconcile-daily.php [--date=AAAA-MM-DD] [--ws=ID] [--json] [--dry-run]

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use App\Billing\DailyReconciliation;
use App\Database\Connection;

$opts = getopt('', ['date:', 'ws:', 'json', 'dry-run']);
$tz = new DateTimeZone('America/Sao_Paulo');
$day = isset($opts['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$opts['date'])
    ? (string)$opts['date']
    : (new DateTimeImmutable('yesterday', $tz))->format('Y-m-d');
$ws = isset($opts['ws']) ? [(int)$opts['ws']] : null;

$lock = fopen(sys_get_temp_dir() . '/upscale-reconcile-daily.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);

$reports = DailyReconciliation::run(Connection::make(), $day, $ws, !isset($opts['dry-run']));
if (isset($opts['json'])) {
    echo json_encode($reports, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    exit(0);
}
$issues = 0;
foreach ($reports as $r) {
    $issues += $r['issues_count'];
    printf("%s ws=%d pagos=%d valor=%.2f entregues=%d comissao_estimada=%.2f divergencias=%d\n",
        $r['day'], $r['workspace_id'], $r['paid_count'], $r['paid_amount'], $r['delivered_count'], $r['commission_estimate'], $r['issues_count']);
}
echo gmdate('c') . " conciliacao-diaria dia=$day clientes=" . count($reports) . " divergencias=$issues\n";
