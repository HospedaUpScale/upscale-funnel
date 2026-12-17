<?php

// Implantar cliente (só super admin). Ver App\Onboarding\ClientOnboarding.
// GET  ?id=WS                       → kit: mensagem pronta para a plataforma + etapas conferidas agora
// GET  ?options=1                   → plataformas e parceiros para o formulário
// POST {action:'create', name, platform, site|offer_domain, commission_pct, collection_method, billing_cycle, partner_id?, contact_name?, contact_whatsapp?}
// POST {action:'rotate_token', workspace_id}  → token novo (o antigo vale por mais 24 h)
// POST {action:'revoke_previous_token', workspace_id} → encerra o token antigo na hora

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\AdminAuth;
use App\Http\JsonResponse;
use App\Onboarding\ClientOnboarding;

if (class_exists(\App\Auth\Access::class)) {
    $auth = \App\Auth\Access::requireAuth($wsRepo, $config);
} else {
    $auth = (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
    if (!$auth) JsonResponse::error('Não autenticado. Entre novamente.', 401);
}
if (($auth['role'] ?? '') !== 'super_admin') JsonResponse::error('Só o master implanta clientes.', 403, ['code' => 'forbidden']);
header('Cache-Control: no-store');
$userId = !empty($auth['user_id']) ? (int)$auth['user_id'] : null;

try {
    if ($request->method() === 'GET') {
        if ($request->get('options')) {
            $partners = $pdo->query("SELECT w.id, w.name FROM partner_profiles p JOIN workspaces w ON w.id = p.partner_id WHERE w.status = 'active' ORDER BY w.name")->fetchAll(PDO::FETCH_ASSOC);
            JsonResponse::send(['status' => 'success',
                'platforms' => array_map(fn($k, $v) => ['id' => $k, 'label' => $v], array_keys(ClientOnboarding::PLATFORMS), ClientOnboarding::PLATFORMS),
                'partners' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']], $partners)]);
        }
        $id = (int)($request->get('id') ?? 0);
        JsonResponse::send(['status' => 'success', 'kit' => ClientOnboarding::kit($pdo, $id)]);
    }
    $in = $request->all();
    switch ((string)($in['action'] ?? '')) {
        case 'create':
            $r = ClientOnboarding::create($pdo, $in, $userId);
            JsonResponse::send(['status' => 'success', 'workspace_id' => $r['workspace_id'], 'kit' => ClientOnboarding::kit($pdo, $r['workspace_id'], false), 'message' => 'Cliente criado.']);
        case 'rotate_token':
            $ws = (int)($in['workspace_id'] ?? 0);
            ClientOnboarding::kit($pdo, $ws, false); // confere que existe
            ClientOnboarding::rotateToken($pdo, $ws);
            JsonResponse::send(['status' => 'success', 'kit' => ClientOnboarding::kit($pdo, $ws, false), 'message' => 'Token novo gerado. O anterior vale por mais 24 horas.']);
        case 'revoke_previous_token':
            $ws = (int)($in['workspace_id'] ?? 0);
            ClientOnboarding::kit($pdo, $ws, false); // confere que existe
            $wsRepo->revokePreviousApiToken($ws);
            JsonResponse::send(['status' => 'success', 'kit' => ClientOnboarding::kit($pdo, $ws, false), 'message' => 'Token anterior encerrado.']);
        default:
            JsonResponse::error('Ação desconhecida.', 400);
    }
} catch (\InvalidArgumentException | \DomainException $e) {
    JsonResponse::error($e->getMessage(), 422);
}
