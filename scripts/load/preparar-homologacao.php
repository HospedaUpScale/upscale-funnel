<?php
// upScale — prepara a HOMOLOGAÇÃO para o teste de carga (scripts/load/funil.k6.js).
// Cria (ou reaproveita) o cliente "carga-teste" com o Pix de teste ligado e uma oferta ativa, e mostra as
// variáveis para o k6. O token de API é gerado aqui e só aparece no terminal de quem roda: não cole em chat.
// Recusa rodar sem LOAD_TEST_ALLOWED=1 (só defina essa variável na homologação, nunca em produção).
// Uso: LOAD_TEST_ALLOWED=1 php scripts/load/preparar-homologacao.php [--apagar]

declare(strict_types=1);

require_once __DIR__ . '/../../src/autoload.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (getenv('LOAD_TEST_ALLOWED') !== '1') {
    fwrite(STDERR, "Recusado: defina LOAD_TEST_ALLOWED=1, e só na homologação. Este cliente gera vendas e Pix de teste.\n");
    exit(1);
}

use App\Database\Connection;
use App\Support\PixTestMode;

$pdo = Connection::make();
$slug = 'carga-teste';
$st = $pdo->prepare('SELECT id FROM workspaces WHERE slug = ?');
$st->execute([$slug]);
$wsId = (int)$st->fetchColumn();

if (in_array('--apagar', $argv, true)) {
    if ($wsId) {
        (new \App\Maintenance\ClientPurge($pdo))->deleteClient($wsId);
        echo "Cliente de carga apagado (id $wsId).\n";
    }
    exit(0);
}

$apiToken = 'carga_' . bin2hex(random_bytes(16));
if (!$wsId) {
    $pdo->prepare("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status) VALUES ('merchant', 'Teste de carga', ?, ?, ?, 'active')")
        ->execute([$slug, hash('sha256', $apiToken), hash('sha256', 'adm_' . $apiToken)]);
    $wsId = (int)$pdo->lastInsertId();
} else {
    $pdo->prepare('UPDATE workspaces SET api_token_hash = ?, admin_token_hash = ?, status = ? WHERE id = ?')
        ->execute([hash('sha256', $apiToken), hash('sha256', 'adm_' . $apiToken), 'active', $wsId]);
}
PixTestMode::enable($pdo, $wsId);

$st = $pdo->prepare("SELECT id FROM upsell_offers WHERE workspace_id = ? AND is_active = 1 ORDER BY id LIMIT 1");
$st->execute([$wsId]);
$offerId = (int)$st->fetchColumn();
if (!$offerId) {
    $cfg = json_encode(['title' => 'Oferta de carga', 'price' => 9.9, 'quota_count' => 10]);
    $pdo->prepare("INSERT INTO upsell_offers (workspace_id, title, price, quota_count, slug, is_active, is_published, published_config) VALUES (?, 'Oferta de carga', 9.9, 10, ?, 1, 1, ?)")
        ->execute([$wsId, 'carga-' . bin2hex(random_bytes(3)), $cfg]);
    $offerId = (int)$pdo->lastInsertId();
}

echo "Cliente de carga pronto (id $wsId), Pix de teste ligado por " . PixTestMode::HOURS . " h.\n";
echo "Use no k6 (só neste terminal):\n";
echo "  API_TOKEN=$apiToken\n";
echo "  OFFER_ID=$offerId\n";
echo "Ao terminar: LOAD_TEST_ALLOWED=1 php scripts/load/preparar-homologacao.php --apagar\n";
