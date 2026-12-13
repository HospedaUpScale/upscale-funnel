<?php
/**
 * Conferência automática dos Pix da FastSoft: a cada minuto, pergunta à FastSoft pelas cobranças ainda
 * pendentes das últimas 2 horas (as de mais de 30 min, uma vez a cada 10 min, para não sobrecarregar a API). Se alguma foi paga e o aviso (webhook) se perdeu ou falhou, libera as
 * cotas na hora pelo mesmo caminho do pagamento normal. Idempotente. Roda em deploy/start.sh.
 * Uso manual: php scripts/pix-reconcile.php [--hours=2]
 */

use App\Database\Connection;
use App\Pix\FastSoftGateway;
use App\Pix\FastSoftSync;
use App\Repositories\WorkspaceRepository;

require_once __DIR__ . '/../src/autoload.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$opts = getopt('', ['hours:']);
$hours = max(1, min(48, (int)($opts['hours'] ?? 2)));
$config = require __DIR__ . '/../config/config.php';
$pdo = Connection::make();
$since = gmdate('Y-m-d H:i:s', time() - $hours * 3600);

$st = $pdo->prepare("SELECT t.*, o.workspace_id FROM transactions t JOIN orders o ON o.id = t.order_id
    WHERE t.gateway = ? AND t.status IN ('pending','expired') AND t.created_at >= ? AND t.gateway_tx_id IS NOT NULL AND t.gateway_tx_id <> ''
    ORDER BY t.id DESC LIMIT 200");
$st->execute([FastSoftGateway::PROVIDER, $since]);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

$repo = new WorkspaceRepository($pdo);
$gw = [];
$checked = $settled = $failed = 0;
foreach ($rows as $tx) {
    $ws = (int)$tx['workspace_id'];
    if (!array_key_exists($ws, $gw)) {
        $w = $repo->findById($ws);
        $creds = $w && strtolower((string)$w->gatewayProvider) === FastSoftGateway::PROVIDER && is_array($w->gatewayCredentials) ? $w->gatewayCredentials : [];
        $gw[$ws] = !empty($creds['secret_key']) ? new FastSoftGateway($creds) : null;
    }
    if (!$gw[$ws]) continue;
    // Recentes: todo minuto. Mais de 30 min: cada cobrança uma vez a cada 10 min (rodízio pelo id).
    $age = time() - (int)strtotime((string)$tx['created_at'] . ' UTC');
    if ($age > 1800 && ((int)$tx['id'] % 10) !== ((int)gmdate('i') % 10)) continue;
    $checked++;
    try {
        $r = FastSoftSync::sync($pdo, $config, $gw[$ws], $tx, 'fastsoft_reconcile');
        if (!empty($r['settled'])) $settled++;
    } catch (\App\Pix\GatewayException $e) {
        $failed++;
    }
}
echo gmdate('c') . " pix-reconcile: conferidas=$checked liberadas=$settled sem_resposta=$failed\n";
