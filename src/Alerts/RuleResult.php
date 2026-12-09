<?php

namespace App\Alerts;

/**
 * Resultado de uma regra que olhou só parte dos itens nesta rodada (ex.: checagem de páginas
 * em rodízio). $covered lista as chaves de deduplicação conferidas: só essas podem ser
 * resolvidas sozinhas. Regras que olham tudo devolvem só o array de achados.
 */
final class RuleResult
{
    /**
     * @param array<int, array> $findings
     * @param string[]|null $covered null = olhou tudo
     */
    public function __construct(public array $findings, public ?array $covered = null)
    {
    }
}
