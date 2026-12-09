<?php
/**
 * upScale 2.0 (frente 3): CRM de clientes e ficha do cliente.
 *
 * GET  ?action=list&q=&filter=all|critical|falling|growing|no_contact&manager=ID|none&stage=&sort=health|name|sales|delta|contact|pix&dir=asc|desc&page=1&per=25
 *      → items (linhas da tabela), total, page, pages, counts {filters, stages, managers}, managers, stages
 * GET  ?action=detail&id=WS → ficha completa (KPIs, gráfico 14 dias, funil do dia, tarefas, linha do tempo, faixa crítica)
 * POST {action:'note', workspace_id, body, contact?:bool}           nota (contact=true também marca o último contato)
 * POST {action:'contact', workspace_id, body?}                      registra um contato com o cliente
 * POST {action:'task', workspace_id, title, assignee_user_id?, due_date?}
 * POST {action:'task_done', workspace_id, task_id, done?:bool}
 * POST {action:'stage', workspace_id, stage}                        onboarding | ativo | em_risco | pausado
 * POST {action:'manager', workspace_id, manager_user_id|null}
 * POST {action:'info', workspace_id, raffle_platform?, contact_name?, contact_whatsapp?}
 *
 * Acesso: super_admin vê todos; Gestor de contas / Operador só os clientes atribuídos; parceiro só as subcontas dele.
 * O CRM é interno da agência: cliente (merchant_admin) não acessa.
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\AdminAuth;
use App\Crm\ClientDirectory;
use App\Crm\ClientList;
use App\Crm\ClientProfileRepository;
use App\Http\JsonResponse;

// ── Autenticação e escopo ─────────────────────────────────────
$hasAccess = class_exists(\App\Auth\Access::class);
if ($hasAccess) {
    $auth = \App\Auth\Access::auth($wsRepo, $config);
} else {
    $auth = (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
}
if (!$auth) {
    JsonResponse::error('Não autenticado. Entre novamente.', 401);
}
$role = (string)($auth['role'] ?? '');
if ($role === 'merchant_admin' || $role === '') {
    JsonResponse::error('O CRM é exclusivo da agência.', 403, ['code' => 'forbidden']);
}

/** null = todos; array = ids visíveis. */
function crm_visible(PDO $pdo, array $auth, bool $hasAccess, $wsRepo): ?array
{
    if ($hasAccess) return \App\Auth\Access::visibleWorkspaceIds($pdo, $auth);
    // Fallback (sem a frente 1): super admin vê tudo; parceiro vê as subcontas.
    if (($auth['role'] ?? '') === 'super_admin') return null;
    $ws = $auth['workspace'] ?? null;
    if (!$ws) return [];
    return array_merge([(int)$ws->id], array_map(fn($w) => (int)$w->id, $wsRepo->findDescendants((int)$ws->id)));
}

function crm_can_see(?array $visible, int $id): bool
{
    return $id > 0 && ($visible === null || in_array($id, $visible, true));
}

function crm_author(PDO $pdo, array $auth): array
{
    $uid = (int)($auth['user_id'] ?? 0);
    if ($uid > 0) {
        $st = $pdo->prepare('SELECT name, email FROM users WHERE id = ?');
        $st->execute([$uid]);
        if ($u = $st->fetch(PDO::FETCH_ASSOC)) return [$uid, (string)($u['name'] ?: $u['email'])];
    }
    return [null, ($auth['role'] ?? '') === 'super_admin' ? 'Master (conta principal)' : 'Equipe'];
}

$visible = crm_visible($pdo, $auth, $hasAccess, $wsRepo);
$dir = new ClientDirectory($pdo);
$stageList = array_map(fn($s) => ['id' => $s, 'label' => ClientProfileRepository::STAGE_LABELS[$s]], ClientProfileRepository::STAGES);
$canManage = in_array($role, ['super_admin', 'account_manager', 'partner_admin'], true); // estágio, gestor, dados
$canAssignManager = in_array($role, ['super_admin', 'account_manager'], true);

// ── Leitura ───────────────────────────────────────────────────
if ($request->method() === 'GET') {
    $action = (string)($request->get('action') ?? 'list');

    if ($action === 'detail') {
        $id = (int)($request->get('id') ?? 0);
        if (!crm_can_see($visible, $id)) JsonResponse::error('Você não tem acesso a este cliente.', 403, ['code' => 'forbidden_workspace']);
        $d = $dir->detail($id);
        if (!$d) JsonResponse::error('Cliente não encontrado.', 404);
        JsonResponse::send(['status' => 'success'] + $d + [
            'managers' => array_values($dir->managers()),
            'stages' => $stageList,
            'can' => ['manage' => $canManage, 'assign_manager' => $canAssignManager],
        ]);
    }

    if ($action === 'list') {
        $rows = $dir->rows($visible);
        $res = ClientList::query($rows, [
            'q' => (string)($request->get('q') ?? ''),
            'filter' => (string)($request->get('filter') ?? 'all'),
            'manager' => (string)($request->get('manager') ?? ''),
            'stage' => (string)($request->get('stage') ?? ''),
            'sort' => (string)($request->get('sort') ?? 'health'),
            'dir' => (string)($request->get('dir') ?? ''),
            'page' => (int)($request->get('page') ?? 1),
            'per' => (int)($request->get('per') ?? 25),
        ]);
        $managers = $dir->managers();
        // Gestores citados nas fichas que não estão mais na equipe também entram no filtro.
        foreach ($rows as $r) {
            if ($r['manager'] && !isset($managers[$r['manager']['id']])) $managers[$r['manager']['id']] = ['id' => $r['manager']['id'], 'name' => $r['manager']['name'], 'email' => '', 'role' => ''];
        }
        JsonResponse::send(['status' => 'success'] + $res + [
            'filters' => array_map(fn($k, $l) => ['id' => $k, 'label' => $l], array_keys(ClientList::FILTERS), ClientList::FILTERS),
            'managers' => array_values($managers),
            'stages' => $stageList,
            'can' => ['manage' => $canManage, 'assign_manager' => $canAssignManager],
        ]);
    }

    JsonResponse::error('Ação desconhecida.', 400);
}

if ($request->method() !== 'POST') {
    JsonResponse::error('Method not allowed', 405);
}

// ── Escrita ───────────────────────────────────────────────────
$in = $request->all();
$action = (string)($in['action'] ?? '');
$wsId = (int)($in['workspace_id'] ?? 0);
if (!crm_can_see($visible, $wsId) || !$dir->workspaces([$wsId])) {
    JsonResponse::error('Você não tem acesso a este cliente.', 403, ['code' => 'forbidden_workspace']);
}
[$userId, $author] = crm_author($pdo, $auth);
$profiles = $dir->profiles();

try {
    switch ($action) {
        case 'note':
            $contact = !empty($in['contact']);
            $note = $dir->notes()->add($wsId, (string)($in['body'] ?? ''), $contact ? 'contact' : 'note', $userId, $author);
            if ($contact) $profiles->touchContact($wsId);
            JsonResponse::send(['status' => 'success', 'note' => $note, 'message' => $contact ? 'Contato registrado.' : 'Nota salva.']);

        case 'contact':
            $body = trim((string)($in['body'] ?? '')) ?: 'Contato com o cliente registrado.';
            $note = $dir->notes()->add($wsId, $body, 'contact', $userId, $author);
            $profiles->touchContact($wsId);
            JsonResponse::send(['status' => 'success', 'note' => $note, 'message' => 'Contato registrado.']);

        case 'task':
            $assignee = (int)($in['assignee_user_id'] ?? 0) ?: null;
            if ($assignee && !isset($dir->managers()[$assignee])) throw new InvalidArgumentException('Responsável não faz parte da equipe.');
            $task = $dir->tasks()->create($wsId, (string)($in['title'] ?? ''), $assignee, isset($in['due_date']) ? (string)$in['due_date'] : null, $userId, $author);
            JsonResponse::send(['status' => 'success', 'task' => $task, 'message' => 'Tarefa criada.']);

        case 'task_done':
            $done = !array_key_exists('done', $in) || !empty($in['done']);
            $task = $dir->tasks()->setDone((int)($in['task_id'] ?? 0), $wsId, $done, $userId);
            if (!$task) JsonResponse::error('Tarefa não encontrada.', 404);
            JsonResponse::send(['status' => 'success', 'task' => $task, 'message' => $done ? 'Tarefa concluída.' : 'Tarefa reaberta.']);

        case 'stage':
            if (!$canManage) JsonResponse::error('Seu acesso não permite mudar o estágio.', 403, ['code' => 'forbidden']);
            $stage = (string)($in['stage'] ?? '');
            $before = $profiles->get($wsId)['stage'];
            $profiles->setStage($wsId, $stage);
            if ($before !== $stage) {
                $L = ClientProfileRepository::STAGE_LABELS;
                $dir->notes()->add($wsId, 'De "' . $L[$before] . '" para "' . $L[$stage] . '".', 'stage', $userId, $author);
            }
            JsonResponse::send(['status' => 'success', 'stage' => $stage, 'message' => 'Estágio atualizado.']);

        case 'manager':
            if (!$canAssignManager) JsonResponse::error('Seu acesso não permite trocar o gestor.', 403, ['code' => 'forbidden']);
            $mid = (int)($in['manager_user_id'] ?? 0) ?: null;
            $team = $dir->managers();
            if ($mid && !isset($team[$mid])) throw new InvalidArgumentException('Gestor não faz parte da equipe.');
            $before = $profiles->get($wsId)['manager_user_id'];
            $profiles->setManager($wsId, $mid);
            if ($before !== $mid) {
                $dir->notes()->add($wsId, $mid ? 'Gestor agora é ' . $team[$mid]['name'] . '.' : 'Cliente ficou sem gestor.', 'manager', $userId, $author);
            }
            JsonResponse::send(['status' => 'success', 'manager' => $mid ? ['id' => $mid, 'name' => $team[$mid]['name']] : null, 'message' => 'Gestor atualizado.']);

        case 'info':
            if (!$canManage) JsonResponse::error('Seu acesso não permite alterar os dados.', 403, ['code' => 'forbidden']);
            $profiles->updateInfo($wsId, array_intersect_key($in, array_flip(['raffle_platform', 'contact_name', 'contact_whatsapp'])));
            JsonResponse::send(['status' => 'success', 'profile' => $profiles->get($wsId), 'message' => 'Dados salvos.']);

        default:
            JsonResponse::error('Ação desconhecida.', 400);
    }
} catch (InvalidArgumentException $e) {
    JsonResponse::error($e->getMessage(), 422);
}
