<?php
// upScale — Conciliação com a FastSoft: dá baixa em Pix pago cujo aviso não chegou.
// Roda a cada 5 minutos dentro do container (deploy/start.sh). Uso manual: php scripts/reconcile-run.php

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';
$config = require __DIR__ . '/../config/config.php';

use App\Database\Connection;
use App\Pix\FastSoftReconcile;

$lock = fopen(sys_get_temp_dir() . '/upscale-reconcile.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);

$pdo = Connection::make();
$r = FastSoftReconcile::run($pdo, $config, 200);
if ($r['checked'] > 0) {
    echo gmdate('c') . " conferidos={$r['checked']} liquidados={$r['settled']} erros={$r['errors']}\n";
}
