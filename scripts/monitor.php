<?php
// upScale — Monitor de saúde: confere os clientes com funil ativo (Saúde no painel).
// Roda em laço a cada 2 minutos dentro do container (deploy/start.sh). Uso manual:
//   php scripts/monitor.php            todos os clientes com funil ativo
//   php scripts/monitor.php 4          só o cliente 4
//   php scripts/monitor.php 4 --pix    força a cobrança Pix de teste agora

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';
$config = require __DIR__ . '/../config/config.php';

use App\Database\Connection;
use App\Monitor\HealthMonitor;

// Uma rodada por vez (se a anterior ainda estiver rodando, esta sai).
$lock = fopen(sys_get_temp_dir() . '/upscale-monitor.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);

$pdo = Connection::make();
$m = new HealthMonitor($pdo, $config);
$only = isset($argv[1]) && ctype_digit($argv[1]) ? [(int)$argv[1]] : $m->activeWorkspaces();
$forcePix = in_array('--pix', $argv, true);
foreach ($only as $ws) {
    try {
        $r = $m->runWorkspace($ws, $forcePix);
        $fails = array_filter($r, fn($x) => $x['status'] === 'fail');
        echo gmdate('c') . " ws=$ws checks=" . count($r) . ' falhas=' . count($fails) . "\n";
        foreach ($fails as $f) echo "  FALHA {$f['label']}: {$f['message']}\n";
    } catch (\Throwable $e) {
        fwrite(STDERR, gmdate('c') . " ws=$ws erro: " . $e->getMessage() . "\n");
    }
}
