<?php
/**
 * Recalcula as métricas do painel novo (metrics_daily / metrics_hourly).
 *
 *   php scripts/metrics-run.php                 → hoje e ontem (uso normal do cron)
 *   php scripts/metrics-run.php --backfill=90   → últimos 90 dias (rode uma vez depois do deploy da 0045)
 *   php scripts/metrics-run.php --from=2026-11-01 --to=2026-11-30
 *
 * É idempotente: rodar de novo regrava os mesmos dias com o mesmo resultado.
 * Duas execuções ao mesmo tempo não se atropelam (trava em arquivo).
 *
 * Como agendar no EasyPanel (serviço do app PHP):
 *   1. Abra o serviço do upScale → aba "Advanced" (ou "Cron Jobs", conforme a versão).
 *   2. Adicione um cron a cada 5 minutos (expressão "0-59/5 * * * *", igual a "a cada 5 min") com o comando:
 *        php /var/www/html/scripts/metrics-run.php
 *      (ajuste o caminho para a pasta do projeto dentro do container; é a mesma pasta
 *       onde roda o "php scripts/migrate.php" do deploy).
 *   3. Depois do primeiro deploy com a migração 0045, rode uma vez pelo Console do serviço:
 *        php scripts/migrate.php && php scripts/metrics-run.php --backfill=90
 *   Se o EasyPanel não tiver cron no serviço, use um serviço "Cron" separado com a mesma
 *   imagem e as mesmas variáveis DB_* apontando para o mesmo banco.
 */

use App\Database\Connection;
use App\Metrics\Aggregator;

require_once __DIR__ . '/../src/autoload.php';
$config = require __DIR__ . '/../config/config.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$opts = getopt('', ['backfill::', 'from::', 'to::', 'quiet']);
$quiet = isset($opts['quiet']);
$say = function (string $msg) use ($quiet): void { if (!$quiet) echo $msg . "\n"; };

$lockFile = rtrim(sys_get_temp_dir(), '/') . '/upscale-metrics-run.lock';
$lock = @fopen($lockFile, 'c');
if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
    $say('Outra execução ainda está rodando. Saindo.');
    exit(0);
}

try {
    $pdo = Connection::make();
} catch (\Throwable $e) {
    fwrite(STDERR, 'ERRO ao conectar no banco: ' . $e->getMessage() . "\n");
    exit(1);
}

$agg = new Aggregator($pdo);
try {
    if (!empty($opts['from']) || !empty($opts['to'])) {
        $from = (string)($opts['from'] ?? $opts['to']);
        $to = (string)($opts['to'] ?? $agg->today());
        $r = $agg->run($from, $to, 'backfill');
    } elseif (isset($opts['backfill'])) {
        $r = $agg->backfill((int)($opts['backfill'] ?: 30));
    } else {
        $r = $agg->runRecent();
    }
} catch (\Throwable $e) {
    $msg = $e->getMessage();
    if (stripos($msg, 'no such table') !== false || stripos($msg, "doesn't exist") !== false) {
        $msg .= ' — rode antes: php scripts/migrate.php (migração 0045).';
    }
    fwrite(STDERR, 'ERRO nas métricas: ' . $msg . "\n");
    exit(1);
}

$say(sprintf('Métricas de %s a %s: %d linhas por dia, %d por hora, em %d ms.', $r['from'], $r['to'], $r['rows_daily'], $r['rows_hourly'], $r['duration_ms']));
if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
