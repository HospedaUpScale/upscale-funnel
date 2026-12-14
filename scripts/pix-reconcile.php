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
    WHERE t.gateway = ? AND t.status IN ('pending','expired') AND t.created_at >= ? AND t.gateway_tx_id IS NOT NULL AND t.gateway_tx_id <> '' AND t.review_reason IS NULL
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
    // Menos de 3 min: a tela do comprador e o aviso da FastSoft cuidam. 3 a 30 min: a cada 2 min.
    // Mais de 30 min: a cada 10 min (rodízio pelo id). Mantém a conta bem abaixo do limite da FastSoft.
    $age = time() - (int)strtotime((string)$tx['created_at'] . ' UTC');
    $min = (int)gmdate('i');
    if ($age < 180) continue;
    if ($age <= 1800 && ((int)$tx['id'] % 2) !== ($min % 2)) continue;
    if ($age > 1800 && ((int)$tx['id'] % 10) !== ($min % 10)) continue;
    $checked++;
    try {
        $r = FastSoftSync::sync($pdo, $config, $gw[$ws], $tx, 'fastsoft_reconcile');
        if (!empty($r['settled'])) $settled++;
    } catch (\App\Pix\GatewayException $e) {
        $failed++;
        if ($e->getCode() === 429) break; // limite da FastSoft: para e tenta no próximo minuto
    }
}
echo gmdate('c') . " pix-reconcile: conferidas=$checked liberadas=$settled sem_resposta=$failed\n";
