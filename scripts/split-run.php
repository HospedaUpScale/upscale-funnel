<?php
/**
 * Fechamento dos clientes que pagam a upScale por split no gateway (billing_accounts.collection_method = 'split').
 * Gera o fechamento do último período do ciclo já como pago ("recebido por split") e lança a parte
 * dos parceiros. Não cobra nem manda nada para o cliente. Idempotente. Roda sozinho 1x por dia
 * (deploy/start.sh). Uso manual: php scripts/split-run.php [--date=AAAA-MM-DD]
 */

use App\Billing\Billing;
use App\Database\Connection;

require_once __DIR__ . '/../src/autoload.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$opts = getopt('', ['date:']);
$tz = new DateTimeZone('America/Sao_Paulo');
$today = isset($opts['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$opts['date']) ? new DateTimeImmutable((string)$opts['date'], $tz) : Billing::today();
$pdo = Connection::make();
$r = Billing::settleSplit($pdo, $today);
echo gmdate('c') . ' split: criadas=' . implode(',', $r['created']) . ' pagas=' . implode(',', $r['paid']) . "\n";
