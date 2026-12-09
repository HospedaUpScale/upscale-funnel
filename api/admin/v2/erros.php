<?php
/**
 * Central de erros (frente 6) — API da tela hub/v2/erros.html.
 *
 * GET  ?action=list&tab=abertos|resolvidos|ignorados&workspace_id=&severity=&period=24h|7d|30d|90d&q=
 * GET  ?action=detail&id=
 * GET  ?action=timeline&id=&session=      (caminho de uma pessoa afetada)
 * GET  ?action=assignees
 * GET  ?action=badge                       (número para o selo do menu)
 * POST {action:"status", id, status: novo|investigando|resolvido|ignorado}
 * POST {action:"assign", id, user_id|null}
 *
 * Acesso: super_admin vê tudo (inclusive erros sem cliente); parceiro vê os próprios clientes;
 * cliente vê só o próprio workspace. Checagem sempre aqui no servidor.
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\AdminAuth;
use App\Errors\ErrorCenter;
use App\Http\JsonResponse;

// src/Auth/Access.php (frente 1) aceita também Gestor de contas e Operador; sem ele, AdminAuth puro.
$auth = class_exists(\App\Auth\Access::class)
    ? \App\Auth\Access::auth($wsRepo, $config)
    : (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
if (!$auth) {
    JsonResponse::error('Sessão expirada. Entre de novo.', 401);
}

/** Workspaces visíveis: null = todos. Usa src/Auth/Access.php (frente 1) quando existir. */
function erros_allowed(array $auth, $wsRepo): ?array
{
    if (class_exists(\App\Auth\Access::class) && method_exists(\App\Auth\Access::class, 'visibleWorkspaceIds')) {
        try {
            $ids = \App\Auth\Access::visibleWorkspaceIds(\App\Database\Connection::make(), $auth);
            return $ids === null ? null : array_map('intval', (array)$ids);
        } catch (\Throwable $e) {
            // cai no fallback abaixo
        }
    }
    if (($auth['role'] ?? '') === 'super_admin') return null;
    $ws = $auth['workspace'] ?? null;
    if (!$ws) return [];
    $ids = [(int)$ws->id];
    if (($auth['role'] ?? '') === 'partner_admin') {
        foreach ($wsRepo->findDescendants((int)$ws->id) as $d) $ids[] = (int)$d->id;
    }
    return $ids;
}

$allowed = erros_allowed($auth, $wsRepo);
$center = new ErrorCenter($pdo);

try {
    if ($request->method() === 'GET') {
        $action = (string)($request->get('action') ?? 'list');

        if ($action === 'list') {
            $wsFilter = (int)($request->get('workspace_id') ?? 0);
            if ($wsFilter && $allowed !== null && !in_array($wsFilter, $allowed, true)) {
                JsonResponse::error('Você não tem acesso a este cliente.', 403);
            }
            $data = $center->list($allowed, [
                'tab' => (string)($request->get('tab') ?? 'abertos'),
                'workspace_id' => $wsFilter,
                'severity' => (string)($request->get('severity') ?? ''),
                'period' => (string)($request->get('period') ?? ''),
                'since' => ($eb = (function ($r) { $k = (string)($r->get('period') ?? ''); if (!in_array($k, ['month', 'custom'], true)) return [null, null]; $P = \App\Support\Period::resolve(['period' => $k, 'month' => $r->get('month'), 'from' => $r->get('from'), 'to' => $r->get('to')]); return \App\Billing\SalesLedger::utcBounds($P['from'], $P['to']); })($request))[0], 'until' => $eb[1],
                'q' => trim((string)($request->get('q') ?? '')),
            ]);
            // Clientes para o filtro.
            $clients = [];
            foreach ($wsRepo->all() as $w) {
                if ($w->type === 'super_admin' || $w->type === 'partner_whitelabel') continue;
                if ($allowed !== null && !in_array((int)$w->id, $allowed, true)) continue;
                $clients[] = ['id' => (int)$w->id, 'name' => $w->name];
            }
            JsonResponse::success($data + ['clients' => $clients, 'can_see_system' => $allowed === null]);
        }

        if ($action === 'badge') {
            JsonResponse::success(['errors' => $center->badge($allowed)]);
        }

        if ($action === 'assignees') {
            JsonResponse::success(['users' => $center->assignees($allowed), 'me' => $auth['user_id'] ?? null]);
        }

        $id = (int)($request->get('id') ?? 0);
        $group = $id ? $center->find($id, $allowed) : null;
        if (!$group) {
            JsonResponse::error('Erro não encontrado.', 404);
        }

        if ($action === 'detail') {
            JsonResponse::success(['group' => $center->detail($group)]);
        }
        if ($action === 'timeline') {
            $session = (string)($request->get('session') ?? '');
            if ($session === '') JsonResponse::error('Informe a pessoa (session).', 422);
            JsonResponse::success($center->timeline($group, $session));
        }
        JsonResponse::error('Ação desconhecida.', 400);
    }

    if ($request->method() === 'POST') {
        $in = $request->all();
        $id = (int)($in['id'] ?? 0);
        $group = $id ? $center->find($id, $allowed) : null;
        if (!$group) {
            JsonResponse::error('Erro não encontrado.', 404);
        }
        $action = (string)($in['action'] ?? '');

        if ($action === 'status') {
            $status = (string)($in['status'] ?? '');
            try {
                $center->setStatus($id, $status);
            } catch (\InvalidArgumentException $e) {
                JsonResponse::error($e->getMessage(), 422);
            }
            JsonResponse::success(['group' => $center->detail($center->find($id, $allowed))]);
        }

        if ($action === 'assign') {
            $userId = isset($in['user_id']) && $in['user_id'] !== null && $in['user_id'] !== '' ? (int)$in['user_id'] : null;
            $name = null;
            if ($userId !== null) {
                foreach ($center->assignees($allowed) as $u) {
                    if ($u['id'] === $userId) { $name = $u['name']; break; }
                }
                if ($name === null) JsonResponse::error('Essa pessoa não pode ser responsável por este erro.', 422);
            }
            $center->assign($id, $userId, $name);
            JsonResponse::success(['group' => $center->detail($center->find($id, $allowed))]);
        }

        JsonResponse::error('Ação desconhecida.', 400);
    }

    JsonResponse::error('Método não permitido.', 405);
} catch (\PDOException $e) {
    if (stripos($e->getMessage(), 'error_groups') !== false || stripos($e->getMessage(), 'error_events') !== false) {
        JsonResponse::error('Falta rodar a migração 0048 (central de erros): php scripts/migrate.php', 503);
    }
    throw $e;
}
