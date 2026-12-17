<?php
declare(strict_types=1);

namespace App\Maintenance;

use PDO;

/**
 * Limpeza de dados de clientes (manutenção, só o master usa).
 *
 * - resetData():  zera o movimento do cliente (pedidos, Pix, compradores, eventos, métricas, alertas,
 *                 erros, notas/tarefas, faturas, lives realizadas). Mantém o cadastro e a montagem:
 *                 token, gateway, domínios, campanhas, ofertas, funis, páginas, salas de live.
 * - deleteClient(): resetData() + apaga o cadastro e toda a montagem do cliente.
 * - removeUsersExcept(): apaga logins do painel, menos os informados.
 *
 * Tudo explícito, tabela por tabela (nem toda tabela tem chave estrangeira), dentro de uma transação.
 * Tabela que não existe no banco é pulada. Devolve quantas linhas saíram de cada tabela.
 */
final class ClientPurge
{
    private array $exists = [];

    public function __construct(private PDO $pdo) {}

    /** Quantas linhas cada tabela tem para o cliente (prévia, não apaga nada). */
    public function preview(int $wsId): array
    {
        $out = [];
        foreach ($this->plan($wsId, true) as [$table, $where, $params]) {
            if (!$this->hasTable($table)) continue;
            $st = $this->pdo->prepare("SELECT COUNT(*) FROM $table WHERE $where");
            $st->execute($params);
            $n = (int)$st->fetchColumn();
            if ($n > 0) $out[$table] = ($out[$table] ?? 0) + $n;
        }
        return $out;
    }

    public function resetData(int $wsId): array
    {
        return $this->run(function () use ($wsId) {
            $done = $this->exec($this->plan($wsId, false));
            // Live: a sala continua, mas sem nada no ar e sem agenda marcada como disparada.
            $this->update('live_rooms', "is_live = 0, current_offer_id = NULL, current_ends_at = NULL, viewers_count = 0, pulse_at = NULL, pulse_json = NULL", 'workspace_id = ?', [$wsId]);
            $this->update('live_schedule', 'fired_session_id = NULL, fired_at = NULL', 'room_id IN (SELECT id FROM live_rooms WHERE workspace_id = ?)', [$wsId]);
            return $done;
        });
    }

    public function deleteClient(int $wsId): array
    {
        return $this->run(function () use ($wsId) {
            $done = $this->exec(array_merge($this->plan($wsId, true), [
                ['workspaces', 'id = ?', [$wsId]],
            ]));
            $this->update('workspaces', 'parent_id = NULL', 'parent_id = ?', [$wsId]);
            return $done;
        });
    }

    /** @param int[] $keepIds */
    public function removeUsersExcept(array $keepIds): array
    {
        $keepIds = array_values(array_unique(array_filter(array_map('intval', $keepIds))));
        if (!$keepIds) throw new \InvalidArgumentException('Informe ao menos um usuário para manter.');
        $marks = implode(',', array_fill(0, count($keepIds), '?'));
        return $this->run(fn() => $this->exec([
            ['admin_sessions', "user_id IS NOT NULL AND user_id > 0 AND user_id NOT IN ($marks)", $keepIds],
            ['sale_push_subscriptions', "user_id NOT IN ($marks)", $keepIds],
            ['team_assignments', "user_id NOT IN ($marks)", $keepIds],
            ['team_members', "user_id NOT IN ($marks)", $keepIds],
            ['workspace_memberships', "user_id NOT IN ($marks)", $keepIds],
            ['users', "id NOT IN ($marks)", $keepIds],
        ]));
    }

    /**
     * Ordem: filhos antes dos pais.
     * @return list<array{0:string,1:string,2:array}>
     */
    private function plan(int $ws, bool $everything): array
    {
        $p = [$ws];
        $orders = 'order_id IN (SELECT id FROM orders WHERE workspace_id = ?)';
        $invoices = 'invoice_id IN (SELECT id FROM billing_invoices WHERE workspace_id = ?)';
        $rooms = 'room_id IN (SELECT id FROM live_rooms WHERE workspace_id = ?)';
        $plan = [
            // Movimento de vendas
            ['transactions', $orders, $p],
            ['sale_push_events', $orders, $p],
            ['conversion_events', 'workspace_id = ?', $p],
            ['conversion_events_hourly', 'workspace_id = ?', $p],
            ['offer_views', 'workspace_id = ?', $p],
            ['order_access_tokens', 'workspace_id = ?', $p],
            ['orders', 'workspace_id = ?', $p],
            ['customers', 'workspace_id = ?', $p],
            // Números, alertas e erros
            ['metrics_daily', 'workspace_id = ?', $p],
            ['metrics_hourly', 'workspace_id = ?', $p],
            ['alerts', 'workspace_id = ?', $p],
            ['error_events', 'workspace_id = ?', $p],
            ['error_groups', 'workspace_id = ?', $p],
            ['device_checks', 'workspace_id = ?', $p],
            ['studio_preview_links', 'workspace_id = ?', $p],
            ['audit_log', 'workspace_id = ?', $p],
            // CRM
            ['client_notes', 'workspace_id = ?', $p],
            ['client_tasks', 'workspace_id = ?', $p],
            ['client_profiles', 'workspace_id = ?', $p],
            // Faturas e repasses
            ['billing_invoice_lines', $invoices, $p],
            ['pix_charges', $invoices, $p],
            ['invoice_events', $invoices, $p],
            ['invoice_reports', $invoices, $p],
            ['partner_ledger', 'workspace_id = ?', $p],
            ['billing_invoices', 'workspace_id = ?', $p],
            ['billing_expenses', 'workspace_id = ?', $p],
            // Lives realizadas
            ['live_launches', $rooms, $p],
            ['live_presence', $rooms, $p],
            ['live_sessions', 'workspace_id = ?', $p],
        ];
        if (!$everything) return $plan;
        return array_merge($plan, [
            // Montagem do cliente
            ['live_schedule', $rooms, $p],
            ['live_rooms', 'workspace_id = ?', $p],
            ['flow_variants', 'workspace_id = ?', $p],
            ['flow_versions', 'workspace_id = ?', $p],
            ['offer_flows', 'workspace_id = ?', $p],
            ['funnels', 'workspace_id = ?', $p],
            ['upsell_offers', 'workspace_id = ?', $p],
            ['campaigns', 'workspace_id = ?', $p],
            ['custom_domains', 'workspace_id = ?', $p],
            ['page_templates', 'workspace_id = ?', $p],
            ['billing_accounts', 'workspace_id = ?', $p],
            ['partner_clients', 'workspace_id = ? OR partner_id = ?', [$ws, $ws]],
            ['partner_rules', 'workspace_id = ? OR partner_id = ?', [$ws, $ws]],
            ['partner_split_rules', 'merchant_workspace_id = ? OR partner_workspace_id = ?', [$ws, $ws]],
            ['team_assignments', 'workspace_id = ?', $p],
            ['workspace_memberships', 'workspace_id = ?', $p],
            ['admin_sessions', 'workspace_id = ?', $p],
        ]);
    }

    private function exec(array $plan): array
    {
        $done = [];
        foreach ($plan as [$table, $where, $params]) {
            if (!$this->hasTable($table)) continue;
            $st = $this->pdo->prepare("DELETE FROM $table WHERE $where");
            $st->execute($params);
            if ($st->rowCount() > 0) $done[$table] = ($done[$table] ?? 0) + $st->rowCount();
        }
        return $done;
    }

    private function update(string $table, string $set, string $where, array $params): void
    {
        if (!$this->hasTable($table)) return;
        try {
            $this->pdo->prepare("UPDATE $table SET $set WHERE $where")->execute($params);
        } catch (\PDOException $e) {
            // Coluna antiga ausente em algum banco: não impede a limpeza.
        }
    }

    private function run(callable $fn): array
    {
        $own = !$this->pdo->inTransaction();
        if ($own) $this->pdo->beginTransaction();
        try {
            $r = $fn();
            if ($own) $this->pdo->commit();
            return $r;
        } catch (\Throwable $e) {
            if ($own && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    private function hasTable(string $t): bool
    {
        if (!isset($this->exists[$t])) {
            try { $this->pdo->query("SELECT 1 FROM $t LIMIT 1"); $this->exists[$t] = true; }
            catch (\PDOException $e) { $this->exists[$t] = false; }
        }
        return $this->exists[$t];
    }
}
