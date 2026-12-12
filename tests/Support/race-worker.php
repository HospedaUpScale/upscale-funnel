<?php
// Processo auxiliar do PaymentConcurrencyTest: conecta no mesmo banco, espera o instante combinado
// e tenta liquidar (settle) ou reenviar (due) ao mesmo tempo que os outros processos.
// Uso: php race-worker.php <settle|due> <transaction_id> <inicio_unix_float> <arquivo_de_envios>
// Banco: RACE_DSN, RACE_USER, RACE_PASS no ambiente.

declare(strict_types=1);

require_once __DIR__ . '/../../src/autoload.php';

use App\Support\PaymentSettlement;
use App\Support\RafflePostback;

[$_, $mode, $txId, $startAt, $sentFile] = $argv;

$pdo = new PDO((string)getenv('RACE_DSN'), (string)getenv('RACE_USER'), (string)getenv('RACE_PASS'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
if (str_starts_with((string)getenv('RACE_DSN'), 'sqlite:')) $pdo->exec('PRAGMA busy_timeout = 10000');
\App\Database\Connection::setInstance($pdo);

// "Rifa" simulada: cada envio vira uma linha no arquivo compartilhado.
RafflePostback::$transport = function (string $url, array $headers, string $body) use ($sentFile) {
    file_put_contents($sentFile, getmypid() . "\n", FILE_APPEND | LOCK_EX);
    return [200, '{"ok":true}'];
};

// Lê o registro ainda "pendente" antes de esperar: todos os processos chegam com o mesmo registro velho.
$tx = $pdo->query('SELECT * FROM transactions WHERE id = ' . (int)$txId)->fetch();
$order = $pdo->query('SELECT * FROM orders WHERE id = ' . (int)$tx['order_id'])->fetch();

while (microtime(true) < (float)$startAt) usleep(500);

$config = ['app_env' => 'local'];
try {
    if ($mode === 'settle') {
        $r = PaymentSettlement::settle($pdo, $config, $order, $tx, 'race');
        echo json_encode(['settled' => $r['settled']]);
    } else {
        $r = PaymentSettlement::deliverDue($pdo, $config);
        echo json_encode(['sent' => count($r)]);
    }
} catch (\Throwable $e) {
    echo json_encode(['error' => get_class($e) . ': ' . $e->getMessage()]);
}
