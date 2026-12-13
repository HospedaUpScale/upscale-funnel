<?php
declare(strict_types=1);

namespace App\Campaigns;

use PDO;

/**
 * Liga a ação da rifa à campanha do cliente no upScale.
 *
 * A venda (api/v1/webhook.php) traz:
 *   - campaign_id: o ID da campanha no upScale (como a rifa configura hoje) ou o ID da ação na rifa;
 *   - raffle_campaign_id: o ID da ação na rifa (opcional, quando campaign_id é o ID do upScale);
 *   - campaign_title: o nome da ação (opcional).
 *
 * Regras (nunca sobrescreve o que a equipe definiu):
 *   - campanha achada e sem ID da rifa (vazio ou o padrão "camp_default") → grava o ID da ação;
 *   - campanha achada e sem título → grava o título;
 *   - campanha não achada → não cria nada (a venda fica sem oferta): só as ações que a equipe ligou no
 *     painel mostram oferta. Antes criava uma campanha vazia por ação e o comprador caía na oferta de outra ação.
 * Depois de ligar, as vendas nativas da rifa (raffle_sales) dessa ação passam a apontar para a campanha.
 */
final class CampaignLink
{
    private const PLACEHOLDERS = ['', 'camp_default'];

    public static function resolve(PDO $pdo, int $wsId, string $ref, string $raffleCampaignId = '', string $title = '', string $platform = 'rifa'): ?int
    {
        $ref = mb_substr(trim($ref), 0, 100);
        $raffleCampaignId = mb_substr(trim($raffleCampaignId), 0, 100);
        $title = mb_substr(trim($title), 0, 190);
        $platform = mb_substr(preg_replace('/[^a-z0-9_-]/i', '', strtolower($platform)) ?: 'rifa', 0, 50);

        $campaign = null;
        foreach (array_unique(array_filter([$ref, $raffleCampaignId], 'strlen')) as $key) {
            $st = $pdo->prepare('SELECT id, title, external_campaign_id FROM campaigns WHERE workspace_id = ? AND (external_campaign_id = ? OR id = ?)
                                 ORDER BY (external_campaign_id = ?) DESC, id DESC LIMIT 1');
            $st->execute([$wsId, $key, ctype_digit($key) ? (int)$key : 0, $key]);
            if ($campaign = $st->fetch(PDO::FETCH_ASSOC) ?: null) break;
        }

        $externalId = $raffleCampaignId !== '' ? $raffleCampaignId : ($ref !== '' && !ctype_digit($ref) ? $ref : '');

        if ($campaign) {
            $id = (int)$campaign['id'];
            if ($externalId !== '' && in_array((string)($campaign['external_campaign_id'] ?? ''), self::PLACEHOLDERS, true)) {
                try {
                    $pdo->prepare('UPDATE campaigns SET external_campaign_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$externalId, $id]);
                } catch (\PDOException $e) {
                    // Outra campanha do cliente já usa esse ID da ação: mantém como está.
                }
            }
            if ($title !== '' && trim((string)$campaign['title']) === '') {
                $pdo->prepare('UPDATE campaigns SET title = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$title, $id]);
            }
        } elseif (false) {
            try {
                $pdo->prepare('INSERT INTO campaigns (workspace_id, external_platform, external_campaign_id, title) VALUES (?, ?, ?, ?)')
                    ->execute([$wsId, $platform, $externalId, $title]);
                $id = (int)$pdo->lastInsertId();
            } catch (\PDOException $e) {
                // Duas vendas da ação nova ao mesmo tempo: a outra criou.
                $st = $pdo->prepare('SELECT id FROM campaigns WHERE workspace_id = ? AND external_campaign_id = ? LIMIT 1');
                $st->execute([$wsId, $externalId]);
                $id = (int)($st->fetchColumn() ?: 0);
                if (!$id) throw $e;
            }
        } else {
            return null;
        }

        // Vendas nativas da rifa que chegaram antes da ligação.
        $st = $pdo->prepare('SELECT external_campaign_id FROM campaigns WHERE id = ?');
        $st->execute([$id]);
        $ext = (string)($st->fetchColumn() ?: '');
        if ($ext !== '' && !in_array($ext, self::PLACEHOLDERS, true)) {
            try {
                $pdo->prepare('UPDATE raffle_sales SET campaign_id = ? WHERE workspace_id = ? AND product_id = ? AND campaign_id IS NULL')->execute([$id, $wsId, $ext]);
            } catch (\PDOException $e) {
                // Banco sem a tabela de vendas nativas ainda.
            }
        }
        return $id;
    }
}
