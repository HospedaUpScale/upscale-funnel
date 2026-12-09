<?php

namespace App\Crm;

/**
 * Linha do tempo da ficha: junta notas, tarefas (criadas e concluídas), edições de página
 * do histórico (audit_log) e alertas, do mais recente para o mais antigo.
 */
class Timeline
{
    private const NOTE_TITLES = ['note' => 'Nota', 'contact' => 'Contato com o cliente', 'stage' => 'Estágio alterado', 'manager' => 'Gestor alterado', 'system' => 'Registro'];

    public static function merge(array $notes, array $tasks, array $edits, array $alerts, int $limit = 60): array
    {
        $items = [];
        foreach ($notes as $n) {
            $items[] = ['type' => $n['kind'] === 'note' ? 'note' : $n['kind'], 'at' => (string)$n['created_at'],
                'title' => self::NOTE_TITLES[$n['kind']] ?? 'Nota', 'text' => (string)$n['body'], 'who' => $n['author_name']];
        }
        foreach ($tasks as $t) {
            $items[] = ['type' => 'task', 'at' => (string)$t['created_at'], 'title' => 'Tarefa criada', 'text' => (string)$t['title'], 'who' => $t['created_by_name'] ?? null];
            if (!empty($t['done']) && !empty($t['done_at'])) {
                $items[] = ['type' => 'task_done', 'at' => (string)$t['done_at'], 'title' => 'Tarefa concluída', 'text' => (string)$t['title'], 'who' => null];
            }
        }
        foreach ($edits as $e) {
            $items[] = ['type' => 'edit', 'at' => (string)($e['updated_at'] ?: $e['created_at']), 'title' => 'Página alterada',
                'text' => (string)$e['summary'] . ((int)($e['repeat_count'] ?? 1) > 1 ? ' (' . (int)$e['repeat_count'] . ' salvamentos)' : ''),
                'who' => $e['actor_name'] ?? null];
        }
        foreach ($alerts as $a) {
            $items[] = ['type' => 'alert', 'at' => (string)$a['created_at'], 'title' => !empty($a['critical']) ? 'Alerta crítico' : 'Alerta',
                'text' => trim($a['title'] . ($a['detail'] ? ' · ' . $a['detail'] : '')), 'who' => null];
        }
        usort($items, fn($a, $b) => strcmp($b['at'], $a['at']));
        return array_slice($items, 0, $limit);
    }

    /**
     * Faixa de alerta crítico da ficha. Prioridade:
     *   1. conversão caiu 30% ou mais depois da última edição de página (últimos 7 dias, com pelo menos 30 visitas depois);
     *   2. alerta crítico aberto (frente 5);
     *   3. vendas da semana 40% ou mais abaixo da média.
     * @param array|null $lastEdit linha do audit_log; $conv = ClientStats::conversionAround
     */
    public static function criticalBanner(?array $lastEdit, ?array $conv, array $alerts, ?float $deltaPct, string $nowUtc): ?array
    {
        if ($lastEdit && $conv && $conv['change_pct'] !== null && $conv['change_pct'] <= -30 && $conv['views_after'] >= 30) {
            $at = (string)($lastEdit['updated_at'] ?: $lastEdit['created_at']);
            if (strtotime($nowUtc . ' UTC') - strtotime($at . ' UTC') <= 7 * 86400) {
                $who = $lastEdit['actor_name'] ?: 'alguém da equipe';
                $what = $lastEdit['entity_label'] ? '"' . $lastEdit['entity_label'] . '"' : 'a página';
                return ['kind' => 'conversion_after_edit', 'title' => 'A conversão caiu ' . self::pct(abs($conv['change_pct'])) . ' depois de uma edição',
                    'text' => $who . ' alterou ' . $what . '. Antes: ' . self::pct($conv['before']) . ' de conversão; depois: ' . self::pct($conv['after']) . '.',
                    'who' => $lastEdit['actor_name'], 'at' => $at];
            }
        }
        foreach ($alerts as $a) {
            if (!empty($a['critical'])) return ['kind' => 'alert', 'title' => $a['title'], 'text' => $a['detail'] ?: 'Alerta crítico aberto para este cliente.', 'who' => null, 'at' => $a['created_at']];
        }
        if ($deltaPct !== null && $deltaPct <= -40) {
            return ['kind' => 'sales_drop', 'title' => 'Vendas ' . self::pct(abs($deltaPct)) . ' abaixo da média', 'text' => 'Os últimos 7 dias venderam bem menos que a média das 3 semanas anteriores.', 'who' => null, 'at' => null];
        }
        return null;
    }

    private static function pct(?float $v): string
    {
        return $v === null ? '—' : str_replace('.', ',', (string)round($v, 1)) . '%';
    }
}
