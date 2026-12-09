<?php

namespace App\Alerts\Rules;

use App\Alerts\Context;
use App\Alerts\Rule;
use PDO;

/**
 * Cliente sem contato: nenhuma nota nem tarefa do time na ficha do cliente há X dias.
 * Depende das tabelas client_notes (obrigatória), client_tasks e client_profiles.last_contact_at
 * (se existirem) da frente 3 (CRM, migration 0046).
 * Enquanto client_notes não existir, a regra fica desligada sozinha ("aguardando dados").
 * Cliente cadastrado há menos de X dias não entra.
 */
class NoContactRule extends Rule
{
    public function key(): string { return 'sem_contato'; }
    public function name(): string { return 'Cliente sem contato'; }
    public function description(): string { return 'Nenhuma nota ou tarefa do time na ficha do cliente há X dias.'; }
    public function defaultSeverity(): string { return 'aviso'; }

    public function paramSpec(): array
    {
        return [
            'dias' => ['label' => 'Sem nota ou tarefa há', 'default' => 14, 'min' => 1, 'max' => 120, 'unit' => 'dias'],
        ];
    }

    public function requiredTables(): array
    {
        return ['client_notes'];
    }

    public function evaluate(Context $ctx, array $p): array
    {
        $days = (int)$p['dias'];
        $last = [];
        foreach (['client_notes', 'client_tasks'] as $t) {
            if (!$ctx->tableExists($t) || !$ctx->hasColumn($t, 'workspace_id')) continue;
            $cols = array_values(array_filter(['created_at', 'updated_at', 'done_at', 'completed_at'], fn($c) => $ctx->hasColumn($t, $c)));
            if (!$cols) continue;
            $expr = count($cols) === 1 ? "MAX($cols[0])" : 'MAX(' . ($ctx->driver() === 'mysql' ? 'GREATEST' : 'MAX') . '(' . implode(', ', array_map(fn($c) => "COALESCE($c, '1970-01-01 00:00:00')", $cols)) . '))';
            foreach ($ctx->pdo->query("SELECT workspace_id, $expr AS last_at FROM $t GROUP BY workspace_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ts = $r['last_at'] ? strtotime((string)$r['last_at'] . ' UTC') : 0;
                $ws = (int)$r['workspace_id'];
                $last[$ws] = max($last[$ws] ?? 0, (int)$ts);
            }
        }

        // Último contato registrado na ficha (client_profiles.last_contact_at), se existir.
        if ($ctx->hasColumn('client_profiles', 'last_contact_at')) {
            foreach ($ctx->pdo->query('SELECT workspace_id, last_contact_at FROM client_profiles WHERE last_contact_at IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ws = (int)$r['workspace_id'];
                $last[$ws] = max($last[$ws] ?? 0, (int)strtotime((string)$r['last_contact_at'] . ' UTC'));
            }
        }

        $limit = $ctx->ts() - $days * 86400;
        $out = [];
        foreach ($ctx->workspaces() as $ws => $w) {
            $created = $w['created_at'] ? strtotime($w['created_at'] . ' UTC') : 0;
            if ($created > $limit) continue; // cliente novo
            $ts = $last[$ws] ?? 0;
            if ($ts >= $limit) continue;
            $detail = $ts > 0
                ? sprintf('Última nota ou tarefa há %d dias.', (int)floor(($ctx->ts() - $ts) / 86400))
                : 'Nenhuma nota ou tarefa registrada na ficha ainda.';
            $out[] = $this->finding($ws, 'Cliente sem contato', $detail, 'Ver cliente', '/hub/v2/cliente.html?id=' . $ws);
        }
        return $out;
    }
}
