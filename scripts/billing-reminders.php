<?php
/**
 * Lembretes de fatura (frente 9): no dia do vencimento e 2 dias depois.
 *
 *   php scripts/billing-reminders.php            gera as mensagens e registra o lembrete (invoice_events)
 *   php scripts/billing-reminders.php --dry-run  só mostra, não grava nada
 *   php scripts/billing-reminders.php --date=2026-12-10   simula outro dia
 *
 * Envio automático pelo WhatsApp: DESLIGADO por padrão. Liga com BILLING_REMINDERS_SEND=1 e uma API
 * que aceite POST JSON {phone, message} em WHATSAPP_API_URL (token opcional em WHATSAPP_API_TOKEN,
 * enviado como Bearer). Desligado, a mensagem fica no evento do lembrete para a equipe enviar.
 * Rode uma vez por dia (cron), de manhã.
 */

require_once __DIR__ . '/../src/autoload.php';
$config = require __DIR__ . '/../config/config.php';

use App\Billing\Billing;
use App\Billing\InvoiceReport;
use App\Billing\SalesLedger;
use App\Database\Connection;

$opts = getopt('', ['dry-run', 'date:']);
$dry = isset($opts['dry-run']);
$tz = new DateTimeZone(SalesLedger::TZ);
$today = isset($opts['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$opts['date']) ? new DateTimeImmutable((string)$opts['date'], $tz) : new DateTimeImmutable('now', $tz);

$send = getenv('BILLING_REMINDERS_SEND') === '1' && trim((string)getenv('WHATSAPP_API_URL')) !== '';

/** Envia pela API configurada. true = a API aceitou (2xx). */
$deliver = function (string $phone, string $message): bool {
    $url = trim((string)getenv('WHATSAPP_API_URL'));
    if ($url === '' || !preg_match('#^https://#i', $url) || $phone === '') return false;
    $d = Billing::digits($phone);
    if (strlen($d) <= 11) $d = '55' . $d;
    $headers = ['Content-Type: application/json'];
    $tok = trim((string)getenv('WHATSAPP_API_TOKEN'));
    if ($tok !== '') $headers[] = 'Authorization: Bearer ' . $tok;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode(['phone' => $d, 'message' => $message], JSON_UNESCAPED_UNICODE)]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code >= 200 && $code < 300;
};

$pdo = Connection::make();
$list = InvoiceReport::dueReminders($pdo, $config, $today);
echo 'Lembretes de ' . $today->format('d/m/Y') . ': ' . count($list) . ($dry ? ' (simulação)' : '') . ($send ? ' — envio automático LIGADO' : ' — envio automático desligado') . "\n";

foreach ($list as $r) {
    $inv = $r['invoice'];
    $sent = false;
    if (!$dry && $send && $r['phone'] !== '') $sent = $deliver($r['phone'], $r['message']);
    echo sprintf("- fatura #%d (%s) %s · %s\n", $inv['id'], $r['kind'] === 'due' ? 'vence hoje' : 'vencida há 2 dias', InvoiceReport::brl((float)$inv['amount']),
        $sent ? 'enviada' : ($r['phone'] === '' ? 'sem WhatsApp cadastrado' : 'mensagem pronta'));
    if ($dry) {
        echo '  ' . str_replace("\n", "\n  ", $r['message']) . "\n";
        continue;
    }
    InvoiceReport::logEvent($pdo, (int)$inv['id'], 'reminder', ['kind' => $r['kind'], 'sent' => $sent, 'message' => $r['message']]);
    if ($sent && method_exists(Billing::class, 'remind')) {
        try { Billing::remind($pdo, (int)$inv['id'], ['name' => 'Rotina automática']); } catch (\Throwable $e) { }
    }
}
