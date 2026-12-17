<?php
// upScale — prepara a HOMOLOGAÇÃO para o teste de carga (scripts/load/funil.k6.js). Decisão D-28.
// Cria (ou reaproveita) N clientes "carga-teste-NN", cada um com o próprio token de API, ação com funil
// (upsell + downsell), domínio de teste, plano com split e Pix de teste ligado. Grava tudo num arquivo JSON
// que o k6 lê. O arquivo tem os tokens de teste: não cole em chat nem guarde no git (*.json aqui é ignorado).
// Recusa rodar sem LOAD_TEST_ALLOWED=1 (só defina essa variável na homologação, nunca em produção).
// Uso: LOAD_TEST_ALLOWED=1 php scripts/load/preparar-homologacao.php [--clientes=20] [--dominio=carga.homolog.exemplo] [--saida=ARQUIVO|-]
//      LOAD_TEST_ALLOWED=1 php scripts/load/preparar-homologacao.php --apagar

declare(strict_types=1);

require_once __DIR__ . '/../../src/autoload.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (getenv('LOAD_TEST_ALLOWED') !== '1') {
    fwrite(STDERR, "Recusado: defina LOAD_TEST_ALLOWED=1, e só na homologação. Estes clientes geram vendas e Pix de teste.\n");
    exit(1);
}

use App\Billing\Billing;
use App\Database\Connection;
use App\Support\PixTestMode;

$opts = getopt('', ['clientes:', 'dominio:', 'saida:', 'apagar']);
$pdo = Connection::make();

if (isset($opts['apagar'])) {
    $ids = $pdo->query("SELECT id FROM workspaces WHERE slug = 'carga-teste' OR slug LIKE 'carga-teste-%'")->fetchAll(PDO::FETCH_COLUMN);
    $purge = new \App\Maintenance\ClientPurge($pdo);
    foreach ($ids as $id) $purge->deleteClient((int)$id);
    echo count($ids) . " cliente(s) de carga apagado(s).\n";
    exit(0);
}

$n = (int)($opts['clientes'] ?? 20);
if ($n < 1 || $n > 50) { fwrite(STDERR, "--clientes deve ficar entre 1 e 50.\n"); exit(1); }
$domain = strtolower(trim((string)($opts['dominio'] ?? 'carga.test')));
if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain)) { fwrite(STDERR, "--dominio inválido.\n"); exit(1); }
$out = (string)($opts['saida'] ?? __DIR__ . '/clientes.json');

$one = function (string $sql, array $args) use ($pdo): int {
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return (int)$st->fetchColumn();
};
$clients = [];
for ($i = 1; $i <= $n; $i++) {
    $nn = sprintf('%02d', $i);
    $slug = 'carga-teste-' . $nn;
    $token = 'carga_' . bin2hex(random_bytes(16));
    $hashes = [hash('sha256', $token), hash('sha256', 'adm_' . $token)];
    $ws = $one('SELECT id FROM workspaces WHERE slug = ?', [$slug]);
    if (!$ws) {
        $pdo->prepare("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status) VALUES ('merchant', ?, ?, ?, ?, 'active')")
            ->execute(['Teste de carga ' . $nn, $slug, ...$hashes]);
        $ws = (int)$pdo->lastInsertId();
    } else {
        $pdo->prepare("UPDATE workspaces SET api_token_hash = ?, admin_token_hash = ?, status = 'active' WHERE id = ?")->execute([...$hashes, $ws]);
    }
    PixTestMode::enable($pdo, $ws);

    $ref = 'carga-' . $nn;
    $campaign = $one('SELECT id FROM campaigns WHERE workspace_id = ? AND external_campaign_id = ?', [$ws, $ref]);
    if (!$campaign) {
        $pdo->prepare("INSERT INTO campaigns (workspace_id, external_campaign_id, title, status) VALUES (?, ?, ?, 'active')")->execute([$ws, $ref, 'Ação de carga ' . $nn]);
        $campaign = (int)$pdo->lastInsertId();
    }
    $offers = [];
    foreach (['upsell' => 9.9, 'downsell' => 4.9] as $role => $price) {
        $id = $one('SELECT id FROM upsell_offers WHERE workspace_id = ? AND campaign_id = ? AND offer_role = ? AND is_active = 1 ORDER BY id LIMIT 1', [$ws, $campaign, $role]);
        if (!$id) {
            $title = 'Oferta de carga ' . $nn . ' (' . $role . ')';
            $pdo->prepare('INSERT INTO upsell_offers (workspace_id, campaign_id, offer_role, title, price, quota_count, slug, is_active, is_published, published_config) VALUES (?, ?, ?, ?, ?, 10, ?, 1, 1, ?)')
                ->execute([$ws, $campaign, $role, $title, $price, 'carga-' . $nn . '-' . bin2hex(random_bytes(3)), json_encode(['title' => $title, 'price' => $price, 'quota_count' => 10])]);
            $id = (int)$pdo->lastInsertId();
        }
        $offers[$role] = $id;
    }
    if (!$one('SELECT id FROM offer_flows WHERE workspace_id = ? AND campaign_id = ?', [$ws, $campaign])) {
        $pdo->prepare('INSERT INTO offer_flows (workspace_id, campaign_id, steps, no_repeat, is_active) VALUES (?, ?, ?, 1, 1)')
            ->execute([$ws, $campaign, json_encode([['upsell' => $offers['upsell'], 'downsell' => $offers['downsell']]])]);
    }
    $host = 'c' . $nn . '.' . $domain;
    $pdo->prepare('DELETE FROM custom_domains WHERE workspace_id = ? AND domain <> ?')->execute([$ws, $host]);
    if (!$one('SELECT id FROM custom_domains WHERE domain = ?', [$host])) {
        $pdo->prepare("INSERT INTO custom_domains (workspace_id, domain, status, verification_token, is_primary) VALUES (?, ?, 'active', ?, 1)")->execute([$ws, $host, bin2hex(random_bytes(8))]);
    }
    // Plano com split diário: a rotina de fechamento também trabalha durante o teste.
    Billing::saveAccount($pdo, $ws, ['commission_pct' => 25, 'billing_cycle' => 'daily', 'collection_method' => 'split', 'sales_base' => 'pages']);
    $clients[] = ['nome' => $slug, 'token' => $token, 'oferta' => $offers['upsell'], 'acao' => $ref, 'dominio' => $host];
}

$json = json_encode($clients, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
if ($out === '-') {
    echo $json;
} else {
    if (file_put_contents($out, $json) === false) { fwrite(STDERR, "Não foi possível gravar $out.\n"); exit(1); }
    @chmod($out, 0600);
}
fwrite(STDERR, "$n cliente(s) de carga prontos, Pix de teste ligado por " . PixTestMode::HOURS . " h." . ($out === '-' ? '' : " Arquivo para o k6: $out") . "\n"
    . "Ao terminar: LOAD_TEST_ALLOWED=1 php scripts/load/preparar-homologacao.php --apagar (e apague o arquivo).\n");
