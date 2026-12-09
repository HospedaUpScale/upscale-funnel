<?php

namespace App\Funnel;

use PDO;

/**
 * Rascunho, publicação e versões do funil (migração 0053).
 *
 * - O que o comprador vê é sempre o publicado: offer_flows.steps/no_repeat/rules + flow_variants.
 * - O rascunho fica em offer_flows.draft até alguém clicar em "Publicar".
 * - Cada publicação grava uma versão em flow_versions (foto JSON), e "voltar versão" publica a foto de novo.
 */
final class FlowVersions
{
    /** Erro de banco sem a migração 0053, com mensagem pronta para o usuário. */
    public const NEED_MIGRATION = 'O servidor ainda não tem a atualização do Funil de vendas (migração 0053). Faça a implantação e tente de novo.';

    public static function flowRow(PDO $pdo, int $workspaceId, int $campaignId): ?array
    {
        $st = $pdo->prepare('SELECT * FROM offer_flows WHERE workspace_id = ? AND campaign_id = ? LIMIT 1');
        $st->execute([$workspaceId, $campaignId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Rascunho salvo, ou null (sem rascunho = igual ao publicado). */
    public static function draft(PDO $pdo, int $workspaceId, int $campaignId): ?array
    {
        $row = self::flowRow($pdo, $workspaceId, $campaignId);
        if (!$row || empty($row['draft'])) return null;
        $d = json_decode((string)$row['draft'], true);
        return is_array($d) ? FunnelDefinition::sanitize($d) : null;
    }

    /** Garante a linha do fluxo (desligado e vazio) e devolve o id. */
    public static function ensureFlow(PDO $pdo, int $workspaceId, int $campaignId): int
    {
        $row = self::flowRow($pdo, $workspaceId, $campaignId);
        if ($row) return (int)$row['id'];
        $pdo->prepare('INSERT INTO offer_flows (workspace_id, campaign_id, steps, no_repeat, is_active) VALUES (?, ?, ?, 1, 0)')
            ->execute([$workspaceId, $campaignId, '[]']);
        return (int)$pdo->lastInsertId();
    }

    public static function saveDraft(PDO $pdo, int $workspaceId, int $campaignId, array $def): void
    {
        self::ensureFlow($pdo, $workspaceId, $campaignId);
        $pdo->prepare('UPDATE offer_flows SET draft = ? WHERE workspace_id = ? AND campaign_id = ?')
            ->execute([json_encode(FunnelDefinition::sanitize($def)), $workspaceId, $campaignId]);
    }

    public static function discardDraft(PDO $pdo, int $workspaceId, int $campaignId): void
    {
        $pdo->prepare('UPDATE offer_flows SET draft = NULL WHERE workspace_id = ? AND campaign_id = ?')->execute([$workspaceId, $campaignId]);
    }

    /**
     * Publica a definição (vale na hora para os compradores), limpa o rascunho e grava a versão.
     * @param array{user_id?:?int, name?:?string} $actor
     * @return int número da versão criada
     */
    public static function publish(PDO $pdo, int $workspaceId, int $campaignId, array $def, array $actor = [], string $note = 'Publicado'): int
    {
        $def = FunnelDefinition::sanitize($def);
        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $flowId = self::ensureFlow($pdo, $workspaceId, $campaignId);
            $pdo->prepare('UPDATE offer_flows SET steps = ?, no_repeat = ?, rules = ?, draft = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                ->execute([json_encode(FunnelDefinition::plainSteps($def)), $def['no_repeat'] ? 1 : 0, json_encode($def['rules']), $flowId]);
            $pdo->prepare('DELETE FROM flow_variants WHERE flow_id = ?')->execute([$flowId]);
            $ins = $pdo->prepare('INSERT INTO flow_variants (flow_id, workspace_id, step_index, role, offer_id, weight) VALUES (?, ?, ?, ?, ?, ?)');
            foreach (FunnelDefinition::variantRows($def) as [$i, $role, $offerId, $w]) {
                $ins->execute([$flowId, $workspaceId, $i, $role, $offerId, $w]);
            }
            $isActive = (int)$pdo->query('SELECT is_active FROM offer_flows WHERE id = ' . $flowId)->fetchColumn();
            $no = self::record($pdo, $flowId, $workspaceId, $campaignId, $def, (bool)$isActive, $actor, $note);
            if ($own) $pdo->commit();
            return $no;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    private static function record(PDO $pdo, int $flowId, int $workspaceId, int $campaignId, array $def, bool $isActive, array $actor, string $note): int
    {
        $st = $pdo->prepare('SELECT COALESCE(MAX(version_no), 0) FROM flow_versions WHERE flow_id = ?');
        $st->execute([$flowId]);
        $no = (int)$st->fetchColumn() + 1;
        $snapshot = json_encode(['definition' => $def, 'is_active' => $isActive], JSON_UNESCAPED_UNICODE);
        $pdo->prepare('INSERT INTO flow_versions (flow_id, workspace_id, campaign_id, version_no, snapshot, note, created_by_user_id, created_by_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$flowId, $workspaceId, $campaignId, $no, $snapshot, mb_substr($note, 0, 160),
                !empty($actor['user_id']) ? (int)$actor['user_id'] : null, mb_substr((string)($actor['name'] ?? ''), 0, 120) ?: null]);
        return $no;
    }

    /** Últimas versões (mais nova primeiro), com um resumo do que tinha. */
    public static function history(PDO $pdo, int $workspaceId, int $campaignId, int $limit = 30): array
    {
        $row = self::flowRow($pdo, $workspaceId, $campaignId);
        if (!$row) return [];
        $st = $pdo->prepare('SELECT version_no, snapshot, note, created_by_name, created_at FROM flow_versions WHERE flow_id = ? ORDER BY version_no DESC LIMIT ' . max(1, min(200, $limit)));
        $st->execute([(int)$row['id']]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $v) {
            $snap = json_decode((string)$v['snapshot'], true) ?: [];
            $def = FunnelDefinition::sanitize($snap['definition'] ?? []);
            $tests = 0;
            foreach ($def['steps'] as $s) $tests += ($s['ab']['upsell'] ? 1 : 0) + ($s['ab']['downsell'] ? 1 : 0);
            $out[] = [
                'version' => (int)$v['version_no'],
                'note' => (string)($v['note'] ?? ''),
                'by' => (string)($v['created_by_name'] ?? ''),
                'at' => self::iso((string)$v['created_at']),
                'steps' => count($def['steps']),
                'offers' => count(FunnelDefinition::offerIds($def)),
                'ab_tests' => $tests,
                'definition' => $def,
            ];
        }
        return $out;
    }

    /** Horário gravado pelo banco (UTC) com fuso, para o painel mostrar na hora de quem vê. */
    private static function iso(string $utc): string
    {
        try {
            return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->format(DATE_ATOM);
        } catch (\Exception $e) {
            return $utc;
        }
    }

    /** Definição de uma versão, ou null. */
    public static function version(PDO $pdo, int $workspaceId, int $campaignId, int $versionNo): ?array
    {
        $row = self::flowRow($pdo, $workspaceId, $campaignId);
        if (!$row) return null;
        $st = $pdo->prepare('SELECT snapshot FROM flow_versions WHERE flow_id = ? AND version_no = ? LIMIT 1');
        $st->execute([(int)$row['id'], $versionNo]);
        $snap = $st->fetchColumn();
        if ($snap === false) return null;
        $d = json_decode((string)$snap, true) ?: [];
        return FunnelDefinition::sanitize($d['definition'] ?? []);
    }

    /** Volta para uma versão: publica a foto dela de novo (vira uma versão nova, nada se perde). */
    public static function restore(PDO $pdo, int $workspaceId, int $campaignId, int $versionNo, array $actor = []): ?int
    {
        $def = self::version($pdo, $workspaceId, $campaignId, $versionNo);
        if ($def === null) return null;
        return self::publish($pdo, $workspaceId, $campaignId, $def, $actor, 'Voltou para a versão ' . $versionNo);
    }

    /** Liga ou desliga o funil na hora (sem mexer nas ofertas). */
    public static function setActive(PDO $pdo, int $workspaceId, int $campaignId, bool $on): void
    {
        $pdo->prepare('UPDATE offer_flows SET is_active = ?, updated_at = CURRENT_TIMESTAMP WHERE workspace_id = ? AND campaign_id = ?')
            ->execute([$on ? 1 : 0, $workspaceId, $campaignId]);
    }

    /** Número da última versão publicada (0 = nunca publicado pelo painel novo). */
    public static function lastVersion(PDO $pdo, int $flowId): int
    {
        try {
            $st = $pdo->prepare('SELECT COALESCE(MAX(version_no), 0) FROM flow_versions WHERE flow_id = ?');
            $st->execute([$flowId]);
            return (int)$st->fetchColumn();
        } catch (\PDOException $e) {
            return 0;
        }
    }
}
