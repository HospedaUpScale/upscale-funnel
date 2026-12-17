<?php
/**
 * upScale 2.0 — Financeiro do super admin (frente 8).
 *
 * GET  ?view=overview&month=YYYY-MM   KPIs do mês, entradas x saídas por semana, próximos repasses, status do Pix
 * GET  ?view=invoices&status=&q=&workspace_id=&month=&page=&per_page=
 * GET  ?view=invoice&id=               fatura + linhas + snapshot + histórico + links de WhatsApp
 * GET  ?view=plans                     plano de cobrança de cada cliente
 * GET  ?view=expenses&month=           custos lançados no mês
 * GET  ?view=payouts                   repasses (partner_payouts da frente 10, se existir)
 * GET  ?view=cycle_preview             prévia de "Gerar faturas do ciclo"
 * POST action=generate_cycle {workspace_ids?} | create_invoice {workspace_id, from, to, campaign_id?}
 *      | mark_paid {invoice_id, proof_url?, note?, paid_on?} | cancel {invoice_id, reason}
 *      | send {invoice_id} | remind {invoice_id} | add_line {invoice_id, kind, description, amount} | remove_line {line_id}
 *      | save_plan {workspace_id, ...plano} | add_expense {...} | delete_expense {expense_id, reason} | save_settings {...}
 *
 * Acesso: finance.read para ler (super_admin vê tudo; gestor de contas só os clientes atribuídos e sem
 * custos/repasses/resultado da agência); finance.write para escrever (só super_admin).
 * Sem a classe Access (frente 1): só super_admin.
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\AdminAuth;
use App\Billing\Billing;
use App\Billing\FinanceOverview;
use App\Billing\SalesLedger;
use App\Http\JsonResponse;

$accessClass = 'App\\Auth\\Access';
$hasAccess = class_exists($accessClass) && method_exists($accessClass, 'can');
$auth = $hasAccess ? $accessClass::auth($wsRepo, $config)
    : (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
if (!$auth) {
    if (($config['app_env'] ?? 'production') !== 'local') JsonResponse::error('Faça login para ver o financeiro.', 401);
    $auth = ['role' => 'super_admin', 'workspace' => null];
}
$role = (string)($auth['role'] ?? '');
$can = function (string $perm) use ($hasAccess, $accessClass, $auth, $role): bool {
    if ($hasAccess) {
        try { return (bool)$accessClass::can($auth, $perm); } catch (\Throwable $e) { }
    }
    return $role === 'super_admin';
};
// O financeiro da agência é tela interna: parceiro e cliente não entram aqui mesmo com finance.read.
if (!in_array($role, ['super_admin', 'account_manager'], true) || !$can('finance.read')) {
    JsonResponse::error('Seu acesso não permite ver o financeiro.', 403, ['code' => 'forbidden']);
}
$isSuper = $role === 'super_admin';
$scope = null;
if (!$isSuper) {
    try { $scope = $hasAccess && method_exists($accessClass, 'visibleWorkspaceIds') ? $accessClass::visibleWorkspaceIds($pdo, $auth) : []; } catch (\Throwable $e) { $scope = []; }
}
$inScope = fn(int $wsId): bool => $scope === null || in_array($wsId, $scope, true);

// Quem está agindo (vai para o histórico).
$actor = (function () use ($auth, $pdo, $role): array {
    $id = isset($auth['user_id']) ? (int)$auth['user_id'] : null;
    $name = null; $email = null;
    if ($id) {
        try {
            $st = $pdo->prepare('SELECT name, email FROM users WHERE id = ?');
            $st->execute([$id]);
            if ($u = $st->fetch(PDO::FETCH_ASSOC)) { $name = $u['name']; $email = $u['email']; }
        } catch (\PDOException $e) { }
    }
    if (!$name) $name = $role === 'super_admin' ? 'Master (conta principal)' : 'Equipe';
    $ip = trim(explode(',', (string)\App\Security\ClientIp::get())[0]);
    return ['id' => $id ?: null, 'name' => $name, 'email' => $email, 'role' => $role, 'ip' => $ip !== '' ? mb_substr($ip, 0, 64) : null];
})();

$names = Billing::workspaceNames($pdo);
$clientNames = Billing::clientNames($pdo);
$withLinks = function (array $inv) use ($pdo, $names): array {
    $acc = Billing::account($pdo, $inv['workspace_id']);
    $client = $acc['contact_name'] ?: ($acc['legal_name'] ?: ($names[$inv['workspace_id']] ?? ''));
    $settings = Billing::settings($pdo);
    $inv['workspace_name'] = $names[$inv['workspace_id']] ?? ('Cliente #' . $inv['workspace_id']);
    $inv['message'] = Billing::message($inv, $client, $settings);
    $inv['reminder_message'] = Billing::message($inv, $client, $settings, 'reminder');
    $inv['whatsapp'] = $acc['whatsapp'];
    $inv['whatsapp_url'] = $acc['whatsapp'] !== '' ? Billing::whatsappUrl($acc['whatsapp'], $inv['message']) : null;
    $inv['reminder_url'] = $acc['whatsapp'] !== '' ? Billing::whatsappUrl($acc['whatsapp'], $inv['reminder_message']) : null;
    return $inv;
};
$loadInvoice = function (int $id) use ($pdo, $inScope): array {
    $inv = Billing::invoice($pdo, $id);
    if (!$inv || !$inScope($inv['workspace_id'])) JsonResponse::error('Fatura não encontrada.', 404);
    return $inv;
};

try {
    if ($request->method() === 'GET') {
        $view = (string)($request->get('view') ?? 'overview');
        switch ($view) {
            case 'overview':
                $fc = (int)($request->get('workspace_id') ?? 0);
                $oScope = ($fc && ($scope === null || in_array($fc, $scope, true))) ? [$fc] : $scope;
                $o = FinanceOverview::overview($pdo, (string)($request->get('month') ?? ''), null, $oScope);
                if ($fc && $oScope === [$fc]) { $o['client_filter'] = $fc; if (isset($o['kpis'])) { $o['kpis']['costs'] = null; $o['kpis']['result'] = null; } }
                if (!$isSuper) {
                    // Gestor de contas: só o que é dos clientes dele.
                    $o['kpis']['payouts'] = null; $o['kpis']['costs'] = null; $o['kpis']['result'] = null;
                    foreach ($o['weekly'] as &$w) { $w['costs'] = 0; $w['payouts'] = 0; $w['out'] = 0; }
                    unset($w);
                }
                JsonResponse::success([
                    'overview' => $o,
                    'pix' => FinanceOverview::pixStatus($pdo),
                    'next_payouts' => $isSuper ? array_slice(FinanceOverview::payouts($pdo, 100, true), 0, 5) : [],
                    'partners_ready' => FinanceOverview::tableExists($pdo, 'partner_payouts'),
                    'can_write' => $can('finance.write'),
                    'is_super' => $isSuper,
                    'cycles' => Billing::CYCLES,
                    'statuses' => Billing::STATUS_LABELS,
                    'expense_categories' => Billing::EXPENSE_CATEGORIES,
                    'sales_bases' => Billing::SALES_BASES,
                    'clients' => array_values(array_filter(array_map(fn($id, $n) => ['id' => $id, 'name' => $n], array_keys($clientNames), $clientNames), fn($c) => $inScope($c['id']))),
                ]);
            case 'invoices':
                JsonResponse::success(FinanceOverview::invoiceList($pdo, [
                    'status' => (string)($request->get('status') ?? ''), 'q' => (string)($request->get('q') ?? ''),
                    'workspace_id' => (int)($request->get('workspace_id') ?? 0), 'month' => (string)($request->get('month') ?? ''),
                    'page' => (int)($request->get('page') ?? 1), 'per_page' => (int)($request->get('per_page') ?? 20), 'scope' => $scope,
                ]));
            case 'invoice':
                $inv = $withLinks($loadInvoice((int)($request->get('id') ?? 0)));
                JsonResponse::success([
                    'invoice' => $inv,
                    'lines' => Billing::lines($pdo, $inv['id']),
                    'snapshot' => Billing::snapshot($pdo, $inv['id']),
                    'history' => Billing::history($pdo, $inv['id']),
                    'account' => Billing::account($pdo, $inv['workspace_id']),
                ]);
            case 'plans':
                JsonResponse::success(['plans' => FinanceOverview::plans($pdo, null, $scope), 'cycles' => Billing::CYCLES, 'sales_bases' => Billing::SALES_BASES]);
            case 'expenses':
                if (!$isSuper) JsonResponse::error('Seu acesso não permite ver os custos da agência.', 403);
                [$ym, $from, $to] = FinanceOverview::monthBounds((string)($request->get('month') ?? ''));
                $list = Billing::expenses($pdo, $from, $to);
                foreach ($list as &$e) $e['workspace_name'] = $e['workspace_id'] ? ($names[$e['workspace_id']] ?? null) : null;
                unset($e);
                JsonResponse::success(['month' => $ym, 'expenses' => $list, 'total' => round(array_sum(array_column($list, 'amount')), 2), 'categories' => Billing::EXPENSE_CATEGORIES]);
            case 'payouts':
                if (!$isSuper) JsonResponse::error('Seu acesso não permite ver os repasses.', 403);
                JsonResponse::success(['ready' => FinanceOverview::tableExists($pdo, 'partner_payouts'), 'payouts' => FinanceOverview::payouts($pdo, 100),
                    'payable' => FinanceOverview::partnerPayable($pdo)]);
            case 'cycle_preview':
                if (!$can('finance.write')) JsonResponse::error('Seu acesso não permite gerar faturas.', 403);
                $rows = Billing::cyclePreview($pdo, null, $scope);
                $create = array_values(array_filter($rows, fn($r) => $r['action'] === 'create'));
                JsonResponse::success(['rows' => $rows, 'to_create' => count($create), 'total' => round(array_sum(array_column($create, 'amount')), 2)]);
            default:
                JsonResponse::error('Visão inválida.', 400);
        }
    }

    if ($request->method() !== 'POST') JsonResponse::error('Use GET ou POST.', 405);
    if (!$can('finance.write')) JsonResponse::error('Seu acesso permite só ver o financeiro.', 403, ['code' => 'forbidden']);

    $in = $request->all();
    $action = (string)($in['action'] ?? '');
    $invoiceId = (int)($in['invoice_id'] ?? 0);
    $wsId = (int)($in['workspace_id'] ?? 0);
    $needClient = function () use ($wsId, $clientNames, $inScope) {
        if (!isset($clientNames[$wsId]) || !$inScope($wsId)) JsonResponse::error('Cliente não encontrado.', 404);
    };

    switch ($action) {
        case 'generate_cycle':
            $only = isset($in['workspace_ids']) && is_array($in['workspace_ids']) ? array_values(array_filter(array_map('intval', $in['workspace_ids']), $inScope)) : $scope;
            if (is_array($only) && !$only) JsonResponse::error('Escolha ao menos um cliente.', 422);
            $r = Billing::generateCycle($pdo, $actor, null, $only, 'manual');
            JsonResponse::success($r + ['message' => $r['created'] ? count($r['created']) . ' fatura(s) gerada(s), total ' . Billing::brl($r['total']) . '.' : 'Nenhuma fatura nova: os períodos fechados já foram cobrados.']);
        case 'create_invoice':
            $needClient();
            $inv = Billing::createInvoice($pdo, $wsId, (string)($in['from'] ?? ''), (string)($in['to'] ?? ''), !empty($in['campaign_id']) ? (int)$in['campaign_id'] : null, ['origin' => 'manual', 'actor' => $actor]);
            JsonResponse::success(['invoice' => $withLinks($inv), 'message' => 'Fatura #' . $inv['id'] . ' criada como rascunho.']);
        case 'mark_paid':
            $loadInvoice($invoiceId);
            $paidOn = (string)($in['paid_on'] ?? '');
            $ok = Billing::markPaid($pdo, $invoiceId, 'manual', array_filter([
                'proof_url' => (string)($in['proof_url'] ?? ''), 'note' => (string)($in['note'] ?? ''),
                'paid_at' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidOn) ? $paidOn : null, 'actor' => $actor,
            ], fn($v) => $v !== null && $v !== ''));
            JsonResponse::success(['invoice' => $withLinks(Billing::invoice($pdo, $invoiceId)), 'changed' => $ok,
                'message' => $ok ? 'Baixa registrada na fatura #' . $invoiceId . '.' : 'Essa fatura já estava paga ou foi cancelada.']);
        case 'cancel':
            $loadInvoice($invoiceId);
            // Estorno acima do limite pede a segunda aprovação (D-35); cancelar fatura em aberto não.
            $cur = Billing::invoice($pdo, $invoiceId);
            if ($cur && $cur['status'] === 'paid' && \App\Approvals\SecondApproval::overLimit((float)$cur['amount'])) {
                $reason = trim(strip_tags((string)($in['reason'] ?? '')));
                if (mb_strlen($reason) < 3) JsonResponse::error('Diga o motivo do cancelamento.', 422);
                \App\Approvals\SecondApproval::gate($pdo, $auth, $in, 'refund_invoice', $invoiceId, 'Estornar a fatura #' . $invoiceId . ' de ' . ($names[$cur['workspace_id']] ?? ''),
                    (float)$cur['amount'], ['status' => 'refunded', 'reason' => $reason]);
            }
            $inv = Billing::cancel($pdo, $invoiceId, (string)($in['reason'] ?? ''), $actor);
            JsonResponse::success(['invoice' => $withLinks($inv), 'message' => $inv['status'] === 'refunded' ? 'Fatura #' . $invoiceId . ' estornada.' : 'Fatura #' . $invoiceId . ' cancelada.']);
        case 'send':
            $loadInvoice($invoiceId);
            JsonResponse::success(['invoice' => $withLinks(Billing::send($pdo, $invoiceId, $actor)), 'message' => 'Fatura marcada como enviada.']);
        case 'remind':
            $loadInvoice($invoiceId);
            JsonResponse::success(['invoice' => $withLinks(Billing::remind($pdo, $invoiceId, $actor)), 'message' => 'Lembrete registrado.']);
        case 'add_line':
            $loadInvoice($invoiceId);
            $inv = Billing::addLine($pdo, $invoiceId, (string)($in['kind'] ?? ''), (string)($in['description'] ?? ''), Billing::money($in['amount'] ?? 0), $actor);
            JsonResponse::success(['invoice' => $withLinks($inv), 'lines' => Billing::lines($pdo, $invoiceId), 'message' => 'Fatura atualizada.']);
        case 'remove_line':
            $st = $pdo->prepare('SELECT invoice_id FROM billing_invoice_lines WHERE id = ?');
            $st->execute([(int)($in['line_id'] ?? 0)]);
            $loadInvoice((int)$st->fetchColumn());
            $inv = Billing::removeLine($pdo, (int)($in['line_id'] ?? 0), $actor);
            JsonResponse::success(['invoice' => $withLinks($inv), 'lines' => Billing::lines($pdo, $inv['id']), 'message' => 'Linha removida.']);
        case 'save_plan':
            $needClient();
            $fields = array_intersect_key($in, array_flip(['legal_name', 'document', 'contact_name', 'whatsapp', 'email', 'commission_pct', 'billing_cycle', 'notes',
                'is_active', 'plan_name', 'fixed_fee', 'per_sale_fee', 'monthly_minimum', 'sales_base', 'collection_method']));
            JsonResponse::success(['account' => Billing::saveAccount($pdo, $wsId, $fields, $actor), 'message' => 'Plano de ' . $names[$wsId] . ' salvo.']);
        case 'add_expense':
            if (!empty($in['workspace_id'])) $needClient();
            JsonResponse::success(['expense' => Billing::addExpense($pdo, $in, $actor), 'message' => 'Custo lançado.']);
        case 'delete_expense':
            Billing::deleteExpense($pdo, (int)($in['expense_id'] ?? 0), (string)($in['reason'] ?? ''), $actor);
            JsonResponse::success(['message' => 'Custo removido.']);
        case 'save_settings':
            if (!$isSuper) JsonResponse::error('Só o super admin altera a conta Pix.', 403);
            Billing::saveSettings($pdo, array_intersect_key($in, array_flip(Billing::SETTINGS)), $actor);
            JsonResponse::success(['pix' => FinanceOverview::pixStatus($pdo), 'message' => 'Conta Pix salva.']);
        default:
            JsonResponse::error('Ação inválida.', 400);
    }
} catch (\InvalidArgumentException | \DomainException $e) {
    JsonResponse::error($e->getMessage(), 422);
} catch (\PDOException $e) {
    api_log_error('financeiro v2: ' . $e->getMessage());
    JsonResponse::error('O banco ainda não tem as tabelas do financeiro novo. Rode as migrations (0041 e 0050).', 503);
}
