<?php
/**
 * upScale 2.0 — Relatório do cliente + Pix da fatura (frente 9).
 *
 * GET  ?invoice_id=        link público (se já gerado), mensagem de WhatsApp pronta, Pix e eventos da fatura
 * POST action=link    {invoice_id}   gera (ou devolve) o link /r/{token}, congela o relatório e prepara o Pix
 *      action=sent    {invoice_id}   marca como enviada (Billing::send) e registra o evento
 *      action=refresh {invoice_id}   refaz os números do relatório (só fatura não paga)
 *      action=rotate  {invoice_id}   troca o link (o antigo para de abrir)
 *
 * Acesso: finance.read para ler e finance.write para escrever (src/Auth/Access.php, frente 1),
 * sempre dentro dos clientes que o usuário enxerga. Sem a classe Access: só super_admin.
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\AdminAuth;
use App\Billing\Billing;
use App\Billing\InvoicePix;
use App\Billing\InvoiceReport;
use App\Http\JsonResponse;

$accessClass = 'App\\Auth\\Access';
$hasAccess = class_exists($accessClass) && method_exists($accessClass, 'can');
$auth = $hasAccess ? $accessClass::auth($wsRepo, $config)
    : (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
if (!$auth) {
    if (($config['app_env'] ?? 'production') !== 'local') JsonResponse::error('Faça login para continuar.', 401);
    $auth = ['role' => 'super_admin', 'workspace' => null];
}
$role = (string)($auth['role'] ?? '');
$can = function (string $perm) use ($hasAccess, $accessClass, $auth, $role): bool {
    if ($hasAccess) {
        try { return (bool)$accessClass::can($auth, $perm); } catch (\Throwable $e) { }
    }
    return $role === 'super_admin';
};
$seesWorkspace = function (int $wsId) use ($hasAccess, $accessClass, $auth, $role, $pdo): bool {
    if ($role === 'super_admin') return true;
    if ($hasAccess && method_exists($accessClass, 'canSeeWorkspace')) {
        try { return (bool)$accessClass::canSeeWorkspace($pdo, $auth, $wsId); } catch (\Throwable $e) { }
    }
    return false;
};

$isPost = $request->method() === 'POST';
$in = $isPost ? $request->all() : [];
$perm = $isPost ? 'finance.write' : 'finance.read';
if (!$can($perm)) JsonResponse::error('Seu acesso não permite esta ação.', 403, ['code' => 'forbidden', 'perm' => $perm]);

$invoiceId = (int)($in['invoice_id'] ?? $request->get('invoice_id') ?? 0);
$invoice = $invoiceId > 0 ? Billing::invoice($pdo, $invoiceId) : null;
if (!$invoice || !$seesWorkspace((int)$invoice['workspace_id'])) JsonResponse::error('Fatura não encontrada.', 404);

$actorName = $role === 'super_admin' ? 'Master (conta principal)' : 'Equipe';
if (!empty($auth['user_id'])) {
    try {
        $st = $pdo->prepare('SELECT name FROM users WHERE id = ?');
        $st->execute([(int)$auth['user_id']]);
        $actorName = (string)($st->fetchColumn() ?: $actorName);
    } catch (\PDOException $e) { }
}
$actor = ['id' => isset($auth['user_id']) ? (int)$auth['user_id'] : null, 'name' => $actorName, 'role' => $role];

/** Resposta padrão: nada de segredo do gateway, só o que o painel mostra. */
$payload = function (array $inv) use ($pdo, $config): array {
    $id = (int)$inv['id'];
    $st = $pdo->prepare('SELECT public_token FROM billing_invoices WHERE id = ?');
    $st->execute([$id]);
    $token = (string)($st->fetchColumn() ?: '');
    $link = $token !== '' ? InvoiceReport::baseUrl($config) . '/r/' . $token : null;
    $acc = Billing::account($pdo, (int)$inv['workspace_id']);
    $out = [
        'invoice' => ['id' => $id, 'workspace_id' => (int)$inv['workspace_id'], 'status' => $inv['status'], 'amount' => (float)$inv['amount'],
            'due_date' => $inv['due_date'] ?? null, 'paid_at' => $inv['paid_at'] ?? null, 'period_start' => $inv['period_start'], 'period_end' => $inv['period_end']],
        'link' => $link,
        'message' => null,
        'whatsapp_url' => null,
        'client_whatsapp' => $acc['whatsapp'] !== '' ? $acc['whatsapp'] : null,
        'pix' => null,
        'events' => InvoiceReport::events($pdo, $id),
    ];
    if ($link) {
        $snap = InvoiceReport::snapshot($pdo, $inv);
        $msg = InvoiceReport::message($inv, InvoiceReport::firstName($acc), $link, $snap);
        $out['message'] = $msg;
        $out['whatsapp_url'] = $acc['whatsapp'] !== '' ? Billing::whatsappUrl($acc['whatsapp'], $msg) : 'https://wa.me/?text=' . rawurlencode($msg);
        $out['report'] = ['revenue' => $snap['revenue'] ?? 0, 'sales_count' => $snap['sales_count'] ?? 0, 'delta_pct' => $snap['delta_pct'] ?? null, 'source' => $snap['source'] ?? 'report'];
    }
    $c = InvoicePix::charge($pdo, $id);
    if ($c) {
        $out['pix'] = ['provider' => $c['provider'], 'dynamic' => $c['dynamic'], 'status' => $c['status'], 'txid' => $c['txid'],
            'amount' => $c['amount'], 'copy_paste' => $c['copy_paste'], 'paid_at' => $c['paid_at'] ?? null];
    }
    return $out;
};

try {
    if (!$isPost) JsonResponse::success($payload($invoice));

    $action = (string)($in['action'] ?? '');
    switch ($action) {
        case 'link':
            if (in_array($invoice['status'], ['cancelled', 'refunded'], true)) throw new \DomainException('Fatura cancelada não tem relatório.');
            InvoiceReport::ensureToken($pdo, $invoiceId);
            InvoiceReport::snapshot($pdo, $invoice);
            InvoicePix::ensure($pdo, $invoice, $config);
            break;
        case 'sent':
            if (method_exists(Billing::class, 'send') && in_array($invoice['status'], ['open', 'sent', 'viewed', 'overdue'], true)) {
                Billing::send($pdo, $invoiceId, $actor);
            } elseif ($invoice['status'] === 'open') {
                Billing::setStatus($pdo, $invoiceId, 'sent');
            }
            InvoiceReport::logEvent($pdo, $invoiceId, 'sent', ['by' => $actorName, 'channel' => (string)($in['channel'] ?? 'whatsapp')]);
            break;
        case 'refresh':
            if ($invoice['status'] === 'paid') throw new \DomainException('Fatura paga: o relatório fica como foi enviado.');
            InvoiceReport::snapshot($pdo, $invoice, true);
            break;
        case 'rotate':
            InvoiceReport::rotateToken($pdo, $invoiceId);
            break;
        default:
            JsonResponse::error('Ação inválida.', 422);
    }
    JsonResponse::success($payload(Billing::invoice($pdo, $invoiceId)));
} catch (\InvalidArgumentException | \DomainException $e) {
    JsonResponse::error($e->getMessage(), 422);
}
