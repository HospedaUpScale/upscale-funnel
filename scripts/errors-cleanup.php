<?php
/**
 * Central de erros: apaga as ocorrências (error_events) com mais de 30 dias.
 * Os grupos (error_groups) ficam, com a contagem total e as pessoas afetadas.
 *
 * Uso: php scripts/errors-cleanup.php [dias]
 * Agendar 1x por dia (cron do EasyPanel), ex.: 30 4 * * * php /var/www/html/scripts/errors-cleanup.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../src/autoload.php';

$days = isset($argv[1]) ? max(1, (int)$argv[1]) : 30;

try {
    $pdo = \App\Database\Connection::make();
    $removed = \App\Errors\Recorder::cleanup($pdo, $days);
    echo "Central de erros: {$removed} ocorrência(s) com mais de {$days} dias apagada(s). Grupos mantidos.\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'ERRO na limpeza da central de erros: ' . $e->getMessage() . "\n");
    exit(1);
}
