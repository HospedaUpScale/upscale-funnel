<?php
/**
 * Monta os lotes de repasse dos parceiros que têm repasse hoje (semanal, a cada 15 dias ou mensal).
 * Confere antes o extrato com as faturas, para nada ficar de fora.
 *
 * Agendar no EasyPanel (Cron), uma vez por dia, de manhã em Brasília (horário em UTC):
 *   15 11 * * *  php /var/www/html/scripts/partners-run.php
 * Uso: php scripts/partners-run.php [--date=AAAA-MM-DD]
 */

use App\Database\Connection;
use App\Partners\Ledger;
use App\Partners\Payouts;

require_once __DIR__ . '/../src/autoload.php';
$config = require __DIR__ . '/../config/config.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$opts = getopt('', ['date::']);
$date = isset($opts['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$opts['date']) ? (string)$opts['date'] : null;

$pdo = Connection::make();
try {
    if (method_exists(Ledger::class, 'sync')) Ledger::sync($pdo);
    $made = Payouts::buildDue($pdo, $date);
    echo 'Lotes montados: ' . count($made) . "\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'Erro ao montar lotes: ' . $e->getMessage() . "\n");
    exit(1);
}
