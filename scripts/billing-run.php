<?php
/**
 * Rotina do financeiro (frente 8): gera as faturas do ciclo que acabou de fechar e marca as vencidas.
 *
 * Idempotente: rodar várias vezes no mesmo dia não duplica fatura (trava por cliente + período
 * em billing_invoices.dedupe_key). Clientes com ciclo "fim da ação" não entram: são faturados
 * à mão no painel.
 *
 * Como agendar (uma vez por dia, de madrugada no horário de Brasília):
 *   - EasyPanel → serviço do app → Cron Jobs (ou um serviço "cron" com a mesma imagem):
 *       10 6 * * *   php /var/www/html/scripts/billing-run.php >> /var/www/html/storage/logs/billing-run.log 2>&1
 *     (06:10 UTC = 03:10 em Brasília; ajuste o caminho para a pasta do app no container)
 *   - Linux comum: `crontab -e` com a mesma linha.
 *
 * Opções:
 *   --dry-run        só mostra o que seria gerado
 *   --date=AAAA-MM-DD  roda como se hoje fosse esse dia (para recuperar um dia perdido)
 */

use App\Billing\Billing;
use App\Database\Connection;

require_once __DIR__ . '/../src/autoload.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$opts = getopt('', ['dry-run', 'date:']);
$tz = new DateTimeZone('America/Sao_Paulo');
$today = isset($opts['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$opts['date'])
    ? new DateTimeImmutable((string)$opts['date'], $tz)
    : Billing::today();

try {
    $pdo = Connection::make();
} catch (\Throwable $e) {
    fwrite(STDERR, '[billing-run] Não conectou no banco: ' . $e->getMessage() . "\n");
    exit(1);
}

$stamp = '[billing-run ' . date('Y-m-d H:i:s') . ' | dia ' . $today->format('Y-m-d') . ']';
$actor = ['name' => 'Rotina automática', 'role' => 'system'];

if (isset($opts['dry-run'])) {
    foreach (Billing::cyclePreview($pdo, $today) as $r) {
        printf("%s %-8s %-30s %s a %s  %s  %s\n", $stamp, $r['action'], mb_substr($r['workspace_name'], 0, 30), $r['period_start'], $r['period_end'],
            Billing::brl((float)$r['amount']), $r['reason']);
    }
    exit(0);
}

try {
    $r = Billing::generateCycle($pdo, $actor, $today, null, 'auto');
    $overdue = Billing::markOverdue($pdo, $today);
    echo $stamp . ' faturas criadas: ' . count($r['created']) . ' (' . Billing::brl($r['total']) . '), puladas: ' . $r['skipped'] . ', vencidas agora: ' . $overdue . "\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, $stamp . ' ERRO: ' . $e->getMessage() . "\n");
    exit(1);
}
