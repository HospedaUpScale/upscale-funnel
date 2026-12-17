<?php
/**
 * Financeiro (só superadmin): cadastro de cobrança dos clientes, faturas, meta e
 * configurações (chave Pix da upScale, prazo, texto da mensagem).
 *
 * GET  ?workspace_id=  → clientes com cadastro, próximo período de cada um, faturas e configurações
 * POST action=save_account | preview | create_invoice | generate_due | set_status | whatsapp | save_settings | save_goal
 */

require_once __DIR__ . '/../bootstrap.php';

use App\Approvals\SecondApproval;
use App\Auth\AdminAuth;
use App\Billing\Billing;
use App\Billing\SalesLedger;
use App\Http\JsonResponse;

$auth = (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
if (!$auth && ($config['app_env'] ?? 'production') !== 'local') JsonResponse::error('Unauthorized. Admin token required.', 401);
if ($auth && $auth['role'] !== 'super_admin') JsonResponse::error('Só o superadmin acessa o financeiro.', 403);

$clients = [];
foreach ($wsRepo->all() as $w) {
    if ($w->type === 'super_admin') continue;
    $clients[$w->id] = ['id' => $w->id, 'name' => $w->name, 'status' => $w->status];
}
$campaignsOf = function (int $wsId) use ($pdo): array {
    try {
        $st = $pdo->prepare('SELECT id, title, status FROM campaigns WHERE workspace_id = ? ORDER BY id DESC');
        $st->execute([$wsId]);
        return array_map(fn($c) => ['id' => (int)$c['id'], 'name' => (string)$c['title'], 'ended' => in_array($c['status'], ['ended', 'inactive'], true)], $st->fetchAll(PDO::FETCH_ASSOC));
    } catch (\PDOException $e) {
        return [];
    }
};
$clientName = function (int $wsId, array $acc) use ($clients): string {
    return $acc['contact_name'] ?: ($acc['legal_name'] ?: ($clients[$wsId]['name'] ?? ''));
};
$withLinks = function (array $inv) use ($pdo, $clientName): array {
    $acc = Billing::account($pdo, $inv['workspace_id']);
    $msg = Billing::message($inv, $clientName($inv['workspace_id'], $acc), Billing::settings($pdo));
    $inv['whatsapp_url'] = $acc['whatsapp'] !== '' ? Billing::whatsappUrl($acc['whatsapp'], $msg) : null;
    $inv['message'] = $msg;
    // Painel antigo só conhece open/sent/paid/cancelled: "vista" e "vencida" aparecem como enviada (com overdue), estorno como cancelada.
    $inv['status_v2'] = $inv['status'];
    $inv['status'] = ['viewed' => 'sent', 'overdue' => 'sent', 'refunded' => 'cancelled'][$inv['status']] ?? $inv['status'];
    return $inv;
};
$actor = $auth ? ['id' => $auth['user_id'] ?? null, 'name' => !empty($auth['user_id']) ? null : 'Master (conta principal)', 'role' => $auth['role']] : ['name' => 'Ambiente local'];
if (!empty($actor['id'])) {
    $st = $pdo->prepare('SELECT name FROM users WHERE id = ?');
    $st->execute([(int)$actor['id']]);
    $actor['name'] = (string)($st->fetchColumn() ?: 'Usuário #' . $actor['id']);
}

try {
    if ($request->method() === 'GET') {
        $filterWs = (int)($request->get('workspace_id') ?? 0);
        $accounts = Billing::accounts($pdo);
        $list = [];
        foreach ($clients as $id => $c) {
            if ($filterWs && $id !== $filterWs) continue;
            $acc = $accounts[$id] ?? Billing::defaultAccount($id);
            $period = Billing::periodFor($acc['billing_cycle']);
            $list[] = [
                'workspace'   => $c,
                'account'     => $acc,
                'next_period' => $period ? ['from' => $period[0], 'to' => $period[1]] : null,
                'preview'     => $period ? Billing::preview($pdo, $id, $period[0], $period[1]) : null,
                'campaigns'   => $campaignsOf($id),
            ];
        }
        JsonResponse::success([
            'clients'  => $list,
            'invoices' => array_map(function ($i) use ($clients, $withLinks) { $i = $withLinks($i); $i['workspace_name'] = $clients[$i['workspace_id']]['name'] ?? ''; return $i; }, Billing::invoices($pdo, $filterWs ?: null)),
            'settings' => Billing::settings($pdo),
            'cycles'   => Billing::CYCLES,
            'goal'     => (function () use ($pdo) { $m = (new DateTimeImmutable('now', new DateTimeZone(SalesLedger::TZ)))->format('Y-m'); return ['period' => $m, 'target' => Billing::goal($pdo, $m)]; })(),
        ]);
    }

    $in = $request->all();
    $action = (string)($in['action'] ?? $request->get('action') ?? '');
    $wsId = (int)($in['workspace_id'] ?? 0);
    $needClient = function () use ($wsId, $clients) {
        if (!isset($clients[$wsId])) JsonResponse::error('Cliente não encontrado.', 404);
    };
    $campaignId = !empty($in['campaign_id']) ? (int)$in['campaign_id'] : null;

    switch ($action) {
        case 'save_account':
            $needClient();
            JsonResponse::success(['account' => Billing::saveAccount($pdo, $wsId, $in, $actor), 'message' => 'Cadastro de cobrança salvo.']);
        case 'preview':
            $needClient();
            JsonResponse::success(['preview' => Billing::preview($pdo, $wsId, SalesLedger::cleanDate((string)($in['from'] ?? '')), SalesLedger::cleanDate((string)($in['to'] ?? '')), $campaignId)]);
        case 'create_invoice':
            $needClient();
            $inv = Billing::createInvoice($pdo, $wsId, (string)($in['from'] ?? ''), (string)($in['to'] ?? ''), $campaignId, ['origin' => 'manual', 'actor' => $actor]);
            JsonResponse::success(['invoice' => $withLinks($inv), 'message' => 'Fatura #' . $inv['id'] . ' criada.']);
        case 'generate_due':
            // Gera a fatura do último período fechado de cada cliente ativo com ciclo diário ou semanal.
            $created = [];
            $skipped = 0;
            foreach (Billing::accounts($pdo) as $id => $acc) {
                if (!$acc['is_active'] || !isset($clients[$id])) continue;
                $period = Billing::periodFor($acc['billing_cycle']);
                if (!$period) continue;
                if (Billing::preview($pdo, $id, $period[0], $period[1])['amount'] <= 0) { $skipped++; continue; }
                try {
                    $inv = Billing::createInvoice($pdo, $id, $period[0], $period[1], null, ['origin' => 'manual', 'actor' => $actor]);
                    $created[] = $inv['id'];
                } catch (\DomainException $e) {
                    $skipped++;
                }
            }
            JsonResponse::success(['created' => $created, 'skipped' => $skipped,
                'message' => count($created) ? count($created) . ' fatura(s) criada(s).' : 'Nenhuma fatura nova: os períodos fechados já foram cobrados.']);
        case 'set_status':
            // Estornar ou reabrir fatura paga acima do limite pede a segunda aprovação (D-35).
            $cur = Billing::invoice($pdo, (int)($in['invoice_id'] ?? 0));
            $to = (string)($in['status'] ?? '');
            if ($auth && $cur && $cur['status'] === 'paid' && in_array($to, ['cancelled', 'refunded', 'open'], true) && SecondApproval::overLimit((float)$cur['amount'])) {
                SecondApproval::gate($pdo, $auth, $in, 'refund_invoice', (int)$cur['id'], ($to === 'open' ? 'Reabrir' : 'Estornar') . ' a fatura paga #' . $cur['id'] . ' de ' . ($clients[$cur['workspace_id']]['name'] ?? ''),
                    (float)$cur['amount'], ['status' => $to === 'open' ? 'open' : 'refunded', 'reason' => 'Cancelada pelo painel']);
            }
            $inv = Billing::setStatus($pdo, (int)($in['invoice_id'] ?? 0), $to, $actor);
            JsonResponse::success(['invoice' => $withLinks($inv)]);
        case 'save_settings':
            JsonResponse::success(['settings' => Billing::saveSettings($pdo, array_intersect_key($in, array_flip(Billing::SETTINGS)), $actor), 'message' => 'Configurações de cobrança salvas.']);
        case 'save_goal':
            Billing::saveGoal($pdo, (string)($in['period'] ?? ''), (float)str_replace(',', '.', (string)($in['target'] ?? 0)));
            JsonResponse::success(['message' => 'Meta salva.']);
        default:
            JsonResponse::error('Ação inválida.', 400);
    }
} catch (\InvalidArgumentException | \DomainException $e) {
    JsonResponse::error($e->getMessage(), 422);
} catch (\PDOException $e) {
    JsonResponse::error('Faça o deploy para criar as tabelas do financeiro (migrações 0041 e 0050).', 503);
}
