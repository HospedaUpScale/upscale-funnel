<?php
/**
 * Alertas (frente 5 do upScale 2.0).
 *
 * GET  ?view=alerts&status=abertos|resolvidos&severity=critico|atencao|aviso&workspace_id=&limit=&offset=
 *        → { alerts, counts, clients, last_run, can: {act, rules}, channels }
 * GET  ?view=rules  → { rules }                         (quem pode editar regras)
 * POST action=seen     ids=[...]                         marca como visto
 * POST action=resolve  id=                               resolve à mão
 * POST action=save_rule key= is_active= severity= params={...}   (quem pode editar regras)
 * POST action=run_now                                    roda o motor agora (quem pode editar regras)
 *
 * Acesso: App\Auth\Access (frente 1) — escopo por visibleWorkspaceIds, ações por 'alerts.manage'
 * (super_admin, gestor de contas, parceiro); cliente (merchant_admin) e operador só leem.
 * Regras: só super_admin. Sem o Access, cai no papel do AdminAuth com a mesma lógica.
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Alerts\AlertStore;
use App\Alerts\Engine;
use App\Alerts\Notifier;
use App\Auth\AdminAuth;
use App\Http\JsonResponse;

// Access (frente 1) aceita também Gestor de contas e Operador; sem ele, AdminAuth puro.
$hasAccess = class_exists('App\\Auth\\Access');
$auth = $hasAccess
    ? \App\Auth\Access::auth($wsRepo, $config)
    : (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
if (!$auth) {
    if (($config['app_env'] ?? 'production') !== 'local') JsonResponse::error('Não autenticado. Entre novamente.', 401);
    $auth = ['role' => 'super_admin', 'workspace' => null]; // ambiente local sem login
}

/**
 * O que quem está logado vê e faz:
 *  scope: ids de workspace visíveis (null = todos)
 *  act:   marcar visto / resolver  (permissão 'alerts.manage' do Access)
 *  rules: editar regras e rodar a checagem (só super_admin: as regras valem para a agência toda)
 * @return array{scope: ?array, act: bool, rules: bool}
 */
$resolveAccess = function (array $auth) use ($pdo, $wsRepo, $hasAccess): array {
    $role = (string)($auth['role'] ?? '');
    $isSuper = $role === 'super_admin';
    if ($hasAccess) {
        return [
            'scope' => \App\Auth\Access::visibleWorkspaceIds($pdo, $auth),
            'act'   => \App\Auth\Access::can($auth, 'alerts.manage'),
            'rules' => $isSuper,
        ];
    }
    // Fallback sem o Access: workspaces acessíveis pelo AdminAuth.
    if ($isSuper) return ['scope' => null, 'act' => true, 'rules' => true];
    $ws = $auth['workspace'] ?? null;
    if (!$ws) return ['scope' => [], 'act' => false, 'rules' => false];
    if ($role === 'partner_admin') {
        $ids = [(int)$ws->id];
        foreach ($wsRepo->findDescendants($ws->id) as $d) $ids[] = (int)$d->id;
        return ['scope' => $ids, 'act' => true, 'rules' => false];
    }
    return ['scope' => [(int)$ws->id], 'act' => false, 'rules' => false];
};
$access = $resolveAccess($auth);
$scope = $access['scope'];

$actor = (function (array $auth) use ($pdo): string {
    $uid = (int)($auth['user_id'] ?? 0);
    if ($uid > 0) {
        try {
            $st = $pdo->prepare('SELECT name, email FROM users WHERE id = ?');
            $st->execute([$uid]);
            if ($u = $st->fetch(PDO::FETCH_ASSOC)) return trim((string)($u['name'] ?: $u['email']));
        } catch (\Throwable $e) {
        }
    }
    if (($auth['role'] ?? '') === 'super_admin') return 'Super admin';
    return $auth['workspace'] ? ('Cliente ' . $auth['workspace']->name) : 'Painel';
})($auth);

$store = new AlertStore($pdo);
$engine = new Engine($pdo, $config);

try {
    if ($request->method() === 'GET') {
        $view = (string)($request->get('view') ?? 'alerts');
        if ($view === 'rules') {
            if (!$access['rules']) JsonResponse::error('Só quem gerencia a operação edita as regras.', 403);
            JsonResponse::success(['rules' => $engine->listRules(), 'channels' => (new Notifier($config))->channels()]);
        }

        $ws = (int)($request->get('workspace_id') ?? 0);
        if ($ws && $scope !== null && !in_array($ws, $scope, true)) JsonResponse::error('Sem acesso a este cliente.', 403);
        $clients = [];
        foreach ($wsRepo->all() as $w) {
            if ($w->type !== 'merchant') continue;
            if ($scope !== null && !in_array((int)$w->id, $scope, true)) continue;
            $clients[] = ['id' => (int)$w->id, 'name' => $w->name];
        }
        JsonResponse::success([
            'alerts'   => $store->list([
                'status'       => (string)($request->get('status') ?? 'abertos'),
                'severity'     => (string)($request->get('severity') ?? ''),
                'workspace_id' => $ws,
                'since' => ($ab = (function ($r) { $k = (string)($r->get('period') ?? ''); if (!in_array($k, ['month', 'custom'], true)) return [null, null]; $P = \App\Support\Period::resolve(['period' => $k, 'month' => $r->get('month'), 'from' => $r->get('from'), 'to' => $r->get('to')]); return \App\Billing\SalesLedger::utcBounds($P['from'], $P['to']); })($request))[0], 'until' => $ab[1],
                'limit'        => (int)($request->get('limit') ?? 200),
                'offset'       => (int)($request->get('offset') ?? 0),
            ], $scope),
            'counts'   => $store->counts($scope),
            'clients'  => $clients,
            'last_run' => $store->lastRun(),
            'can'      => ['act' => $access['act'], 'rules' => $access['rules']],
        ]);
    }

    $in = $request->all();
    $action = (string)($in['action'] ?? $request->get('action') ?? '');
    switch ($action) {
        case 'seen':
            if (!$access['act']) JsonResponse::error('Seu acesso é só de leitura.', 403);
            $ids = is_array($in['ids'] ?? null) ? $in['ids'] : [(int)($in['id'] ?? 0)];
            JsonResponse::success(['changed' => $store->markSeen($ids, $actor, $scope)]);
            // no break (success encerra)
        case 'resolve':
            if (!$access['act']) JsonResponse::error('Seu acesso é só de leitura.', 403);
            $id = (int)($in['id'] ?? 0);
            $a = $store->find($id);
            if (!$a) JsonResponse::error('Alerta não encontrado.', 404);
            if ($scope !== null && !in_array((int)$a['workspace_id'], $scope, true)) JsonResponse::error('Sem acesso a este alerta.', 403);
            $store->resolve($id, $actor, $scope);
            JsonResponse::success(['alert' => AlertStore::present($store->find($id))]);
        case 'save_rule':
            if (!$access['rules']) JsonResponse::error('Só quem gerencia a operação edita as regras.', 403);
            try {
                $rule = $engine->saveRule((string)($in['key'] ?? ''), $in, $actor);
            } catch (\InvalidArgumentException $e) {
                JsonResponse::error($e->getMessage(), 422);
            }
            JsonResponse::success(['rule' => $rule]);
        case 'run_now':
            if (!$access['rules']) JsonResponse::error('Só quem gerencia a operação pode rodar a checagem.', 403);
            @set_time_limit(120);
            JsonResponse::success(['summary' => $engine->run()]);
        default:
            JsonResponse::error('Ação desconhecida.', 400);
    }
} catch (\PDOException $e) {
    if (stripos($e->getMessage(), 'alert') !== false && (stripos($e->getMessage(), 'no such table') !== false || stripos($e->getMessage(), "doesn't exist") !== false)) {
        JsonResponse::error('Faça o deploy das migrations para liberar os alertas (migração 0047).', 503);
    }
    throw $e;
}
