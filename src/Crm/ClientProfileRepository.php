<?php

namespace App\Crm;

use PDO;

/**
 * Ficha do cliente (client_profiles). Uma linha por workspace cliente, criada sob demanda:
 * quem ainda não tem ficha aparece com os valores padrão e ganha a linha na primeira leitura.
 */
class ClientProfileRepository
{
    public const STAGES = ['onboarding', 'ativo', 'em_risco', 'pausado'];
    public const STAGE_LABELS = ['onboarding' => 'Onboarding', 'ativo' => 'Ativo', 'em_risco' => 'Em risco', 'pausado' => 'Pausado'];

    public function __construct(private PDO $pdo) {}

    public static function defaults(int $workspaceId): array
    {
        return [
            'workspace_id' => $workspaceId, 'manager_user_id' => null, 'stage' => 'onboarding', 'raffle_platform' => null,
            'health_score' => null, 'health_updated_at' => null, 'last_contact_at' => null,
            'contact_name' => null, 'contact_whatsapp' => null, 'created_at' => null, 'updated_at' => null,
        ];
    }

    /** Garante a ficha de cada workspace da lista (uma consulta + inserts só dos que faltam). */
    public function ensureMany(array $workspaceIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $workspaceIds))));
        if (!$ids) return;
        $have = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $st = $this->pdo->prepare('SELECT workspace_id FROM client_profiles WHERE workspace_id IN (' . self::marks($chunk) . ')');
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $have[(int)$id] = true;
        }
        $missing = array_values(array_filter($ids, fn($id) => !isset($have[$id])));
        if (!$missing) return;
        $ignore = $this->driver() === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $now = self::now();
        $ins = $this->pdo->prepare("$ignore INTO client_profiles (workspace_id, stage, created_at, updated_at) VALUES (?, 'onboarding', ?, ?)");
        foreach ($missing as $id) $ins->execute([$id, $now, $now]);
    }

    public function get(int $workspaceId): array
    {
        $this->ensureMany([$workspaceId]);
        $st = $this->pdo->prepare('SELECT * FROM client_profiles WHERE workspace_id = ?');
        $st->execute([$workspaceId]);
        return self::normalize($st->fetch(PDO::FETCH_ASSOC) ?: self::defaults($workspaceId));
    }

    /** @return array<int,array> fichas por workspace_id (cria as que faltam). */
    public function many(array $workspaceIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $workspaceIds))));
        $this->ensureMany($ids);
        $out = [];
        foreach ($ids as $id) $out[$id] = self::defaults($id);
        foreach (array_chunk($ids, 500) as $chunk) {
            $st = $this->pdo->prepare('SELECT * FROM client_profiles WHERE workspace_id IN (' . self::marks($chunk) . ')');
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['workspace_id']] = self::normalize($r);
        }
        return $out;
    }

    public function setStage(int $workspaceId, string $stage): void
    {
        if (!in_array($stage, self::STAGES, true)) throw new \InvalidArgumentException('Estágio inválido.');
        $this->update($workspaceId, ['stage' => $stage]);
    }

    public function setManager(int $workspaceId, ?int $userId): void
    {
        $this->update($workspaceId, ['manager_user_id' => $userId ?: null]);
    }

    public function touchContact(int $workspaceId, ?string $at = null): void
    {
        $this->update($workspaceId, ['last_contact_at' => $at ?? self::now()]);
    }

    public function saveHealth(int $workspaceId, int $score): void
    {
        $this->update($workspaceId, ['health_score' => max(0, min(100, $score)), 'health_updated_at' => self::now()], false);
    }

    /** Dados de contato e plataforma da rifa. */
    public function updateInfo(int $workspaceId, array $in): void
    {
        $data = [];
        if (array_key_exists('raffle_platform', $in)) $data['raffle_platform'] = self::cut($in['raffle_platform'], 80);
        if (array_key_exists('contact_name', $in)) $data['contact_name'] = self::cut($in['contact_name'], 120);
        if (array_key_exists('contact_whatsapp', $in)) {
            $digits = preg_replace('/\D+/', '', (string)$in['contact_whatsapp']);
            if ($digits !== '' && (strlen($digits) < 10 || strlen($digits) > 13)) throw new \InvalidArgumentException('WhatsApp inválido. Use DDD + número.');
            $data['contact_whatsapp'] = $digits !== '' ? $digits : null;
        }
        if ($data) $this->update($workspaceId, $data);
    }

    private function update(int $workspaceId, array $data, bool $touch = true): void
    {
        $this->ensureMany([$workspaceId]);
        if ($touch) $data['updated_at'] = self::now();
        $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($data)));
        $st = $this->pdo->prepare("UPDATE client_profiles SET $set WHERE workspace_id = ?");
        $st->execute(array_merge(array_values($data), [$workspaceId]));
    }

    private static function normalize(array $r): array
    {
        $r = $r + self::defaults((int)$r['workspace_id']);
        $r['workspace_id'] = (int)$r['workspace_id'];
        $r['manager_user_id'] = $r['manager_user_id'] !== null ? (int)$r['manager_user_id'] : null;
        $r['health_score'] = $r['health_score'] !== null ? (int)$r['health_score'] : null;
        if (!in_array($r['stage'], self::STAGES, true)) $r['stage'] = 'onboarding';
        return $r;
    }

    private static function cut(mixed $v, int $max): ?string
    {
        $v = trim((string)$v);
        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    private function driver(): string
    {
        return (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    public static function marks(array $a): string
    {
        return implode(',', array_fill(0, count($a), '?'));
    }
}
