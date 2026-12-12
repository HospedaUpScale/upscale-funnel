<?php
// upScale — Reenvio do aviso de cotas pagas à rifa (fila postback_outbox).
// Roda a cada minuto dentro do container (deploy/start.sh). Uso manual: php scripts/postback-run.php

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';
$config = require __DIR__ . '/../config/config.php';

use App\Database\Connection;
use App\Support\PaymentSettlement;

// Uma rodada por vez (se a anterior ainda estiver rodando, esta sai).
$lock = fopen(sys_get_temp_dir() . '/upscale-postback.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);

$pdo = Connection::make();
$r = PaymentSettlement::deliverDue($pdo, $config, 50);
if ($r) {
    echo gmdate('c') . ' reenvios=' . count($r) . "\n";
    foreach ($r as $orderId => $status) echo "  pedido $orderId: $status\n";
}
