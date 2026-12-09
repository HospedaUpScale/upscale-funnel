<?php
/**
 * Rodada do motor de alertas (frente 5). Rode a cada 5 minutos.
 *
 *   php scripts/alerts-run.php            → roda todas as regras ligadas
 *   php scripts/alerts-run.php pix_falhando pagina_fora   → só essas regras
 *
 * Agendar no EasyPanel (serviço do app → aba "Cron Jobs" / "Agendamentos" → adicionar):
 *   Agenda (cron):  *\/5 * * * *          (sem a barra invertida: asterisco/5)
 *   Comando:        php /var/www/html/scripts/alerts-run.php
 *   (ajuste o caminho para a pasta do projeto dentro do contêiner; o comando roda no mesmo
 *    contêiner do app, então usa as mesmas variáveis DB_* e ALERTS_* do Ambiente.)
 * Alternativa sem o recurso de cron do EasyPanel: crontab do servidor com
 *   *\/5 * * * * docker exec <contêiner-do-app> php /var/www/html/scripts/alerts-run.php >> /dev/null 2>&1
 *
 * Duas rodadas nunca se sobrepõem (trava em storage/alerts-run.lock).
 * Avisos de críticos: veja as chaves no topo de src/Alerts/Notifier.php.
 */

use App\Alerts\Engine;
use App\Database\Connection;

require_once __DIR__ . '/../src/autoload.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$config = require __DIR__ . '/../config/config.php';

$lockDir = dirname(__DIR__) . '/storage';
if (!is_dir($lockDir)) @mkdir($lockDir, 0755, true);
$lock = @fopen($lockDir . '/alerts-run.lock', 'c');
if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "[alertas] Outra rodada ainda está em andamento. Saindo.\n";
    exit(0);
}

try {
    $pdo = Connection::make();
    $only = array_slice($argv, 1) ?: null;
    $t0 = microtime(true);
    $sum = (new Engine($pdo, $config))->run(null, $only);
} catch (\Throwable $e) {
    fwrite(STDERR, '[alertas] ERRO: ' . $e->getMessage() . "\n");
    if (stripos($e->getMessage(), 'alert_rules') !== false || stripos($e->getMessage(), 'no such table') !== false) {
        fwrite(STDERR, "Rode as migrations (php scripts/migrate.php) para criar as tabelas de alertas (0047).\n");
    }
    exit(1);
}

printf("[alertas] %s · %.1fs · abertos %d · atualizados %d · resolvidos %d · avisados %d\n",
    gmdate('Y-m-d H:i:s') . ' UTC', microtime(true) - $t0, $sum['opened'], $sum['updated'], $sum['resolved'], $sum['notified']);
foreach ($sum['rules'] as $key => $r) {
    printf("  - %-20s %-10s %s\n", $key, $r['status'], $r['message']);
}
exit(0);
