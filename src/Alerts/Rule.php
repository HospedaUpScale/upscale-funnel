<?php

namespace App\Alerts;

/**
 * Uma regra de alerta: classe pequena que olha o banco e devolve o que está errado agora.
 *
 * - paramSpec(): números que o time edita no painel (aba Regras), com o valor padrão.
 * - requiredTables(): tabelas que precisam existir; se faltar alguma (ex.: tabela de outra
 *   frente que ainda não subiu), o motor pula a regra sem quebrar e mostra "aguardando dados".
 * - evaluate(): devolve a lista de achados (um por cliente/página/fatura). Achado que some na
 *   rodada seguinte resolve o alerta sozinho.
 *
 * Achado: ['workspace_id' => ?int, 'key' => sufixo opcional (ex.: 'offer12'), 'title' => string,
 *          'detail' => string, 'action_label' => string, 'action_url' => string]
 */
abstract class Rule
{
    public const SEVERITIES = ['critico', 'atencao', 'aviso'];

    abstract public function key(): string;

    abstract public function name(): string;

    /** Frase curta, em português simples, do que dispara a regra. */
    abstract public function description(): string;

    abstract public function defaultSeverity(): string;

    /** @return array<string, array{label: string, default: int|float, min?: int|float, max?: int|float, step?: float, unit?: string}> */
    public function paramSpec(): array
    {
        return [];
    }

    /** @return string[] */
    public function requiredTables(): array
    {
        return [];
    }

    /**
     * @param array<string, int|float> $params parâmetros já validados
     * @return array<int, array>|RuleResult
     */
    abstract public function evaluate(Context $ctx, array $params): array|RuleResult;

    /** Valores padrão dos parâmetros. */
    public function defaults(): array
    {
        $out = [];
        foreach ($this->paramSpec() as $k => $s) $out[$k] = $s['default'];
        return $out;
    }

    /** Junta o que veio do banco/painel com os padrões, respeitando mínimo e máximo. */
    public function normalizeParams(?array $raw): array
    {
        $out = [];
        foreach ($this->paramSpec() as $k => $s) {
            $v = $raw[$k] ?? $s['default'];
            if (is_string($v)) $v = str_replace(',', '.', trim($v));
            if (!is_numeric($v)) $v = $s['default'];
            $v = is_int($s['default']) ? (int)round((float)$v) : (float)$v;
            if (isset($s['min']) && $v < $s['min']) $v = $s['min'];
            if (isset($s['max']) && $v > $s['max']) $v = $s['max'];
            $out[$k] = $v;
        }
        return $out;
    }

    /** Monta um achado com os campos esperados pelo motor. */
    protected function finding(?int $workspaceId, string $title, string $detail, string $actionLabel = '', string $actionUrl = '', string $key = ''): array
    {
        return [
            'workspace_id' => $workspaceId,
            'key'          => $key,
            'title'        => $title,
            'detail'       => $detail,
            'action_label' => $actionLabel,
            'action_url'   => $actionUrl,
        ];
    }

    protected static function fmtPct(float $v): string
    {
        return number_format($v, $v == floor($v) ? 0 : 1, ',', '.') . '%';
    }

    protected static function fmtBrl(float $v): string
    {
        return 'R$ ' . number_format($v, 2, ',', '.');
    }
}
