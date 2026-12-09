<?php

namespace App\Studio;

use PDO;

/**
 * Resultados da "Checagem automática" do Estúdio (tabela device_checks, migration 0049).
 * A medição acontece no navegador (iframe do tamanho de cada aparelho); aqui só validamos e guardamos.
 */
final class DeviceChecks
{
    public const STATUSES = ['ok', 'att', 'bad'];
    private const RANK = ['ok' => 0, 'att' => 1, 'bad' => 2];

    public function __construct(private PDO $pdo) {}

    /** Versão do rascunho medido: muda sempre que o rascunho salvo muda. */
    public static function versionOf(array $offerRow): string
    {
        // Só o que aparece na página (tema, nome, preço, quantidade): salvar de novo sem mudar nada não muda a versão.
        $draft = json_decode((string)($offerRow['draft_config'] ?? ''), true);
        $theme = is_array($draft['theme'] ?? null) ? $draft['theme'] : (json_decode((string)($offerRow['theme_config'] ?? ''), true) ?: []);
        unset($theme['updated_at']);
        ksort($theme);
        return substr(sha1(json_encode([$theme, (string)($offerRow['title'] ?? ''), (float)($offerRow['price'] ?? 0), (int)($offerRow['quota_count'] ?? 0)], JSON_UNESCAPED_UNICODE)), 0, 12);
    }

    /** Datas gravadas em UTC; a tela recebe ISO com Z para mostrar no fuso de quem vê. */
    public static function iso(?string $utc): ?string
    {
        if (!$utc) return null;
        return str_replace(' ', 'T', substr($utc, 0, 19)) . 'Z';
    }

    public static function worst(array $statuses): string
    {
        $w = 'ok';
        foreach ($statuses as $s) {
            if (isset(self::RANK[$s]) && self::RANK[$s] > self::RANK[$w]) $w = $s;
        }
        return $w;
    }

    /**
     * Valida o que veio do navegador. Lança \InvalidArgumentException com mensagem simples.
     * Cada item: device, status (ok|att|bad), reasons (lista de frases curtas), width/height opcionais.
     */
    public static function clean(mixed $results): array
    {
        if (!is_array($results) || !$results) throw new \InvalidArgumentException('Nenhum resultado de checagem foi enviado.');
        if (count($results) > count(Devices::ALL)) throw new \InvalidArgumentException('Resultados demais nesta checagem.');
        $out = [];
        foreach ($results as $r) {
            if (!is_array($r)) throw new \InvalidArgumentException('Resultado de checagem inválido.');
            $device = (string)($r['device'] ?? '');
            if (!Devices::exists($device)) throw new \InvalidArgumentException('Aparelho desconhecido: ' . mb_substr($device, 0, 30) . '.');
            if (isset($out[$device])) throw new \InvalidArgumentException('Aparelho repetido na mesma checagem.');
            $status = (string)($r['status'] ?? '');
            if (!in_array($status, self::STATUSES, true)) throw new \InvalidArgumentException('Situação inválida (use ok, att ou bad).');
            $reasons = [];
            foreach (array_slice(is_array($r['reasons'] ?? null) ? $r['reasons'] : [], 0, 12) as $reason) {
                if (is_array($reason)) {
                    $text = trim(strip_tags((string)($reason['text'] ?? '')));
                    $level = in_array($reason['level'] ?? '', self::STATUSES, true) ? $reason['level'] : 'att';
                    $code = preg_replace('/[^a-z_]/', '', (string)($reason['code'] ?? '')) ?: 'outro';
                    $px = isset($reason['px']) && is_numeric($reason['px']) ? max(0, min(5000, (int)round((float)$reason['px']))) : null;
                } else {
                    $text = trim(strip_tags((string)$reason));
                    $level = 'att'; $code = 'outro'; $px = null;
                }
                if ($text === '') continue;
                $item = ['code' => substr($code, 0, 24), 'level' => $level, 'text' => mb_substr($text, 0, 200)];
                if ($px !== null) $item['px'] = $px;
                $reasons[] = $item;
            }
            // A situação nunca pode ser melhor que o pior motivo.
            $status = self::worst(array_merge([$status], array_column($reasons, 'level')));
            $d = Devices::ALL[$device];
            $out[$device] = [
                'device' => $device,
                'status' => $status,
                'reasons' => $reasons,
                'width' => (int)$d['w'],
                'height' => Devices::viewportHeight($device),
            ];
        }
        return array_values($out);
    }

    /** Grava uma rodada (um registro por aparelho). Devolve o resumo. */
    public function save(int $workspaceId, int $offerId, array $clean, string $version, ?int $userId = null): array
    {
        $runId = bin2hex(random_bytes(8));
        $now = gmdate('Y-m-d H:i:s');
        $st = $this->pdo->prepare('INSERT INTO device_checks (workspace_id, offer_id, run_id, device, width, height, status, reasons, version, checked_by, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($clean as $r) {
            $st->execute([$workspaceId, $offerId, $runId, $r['device'], $r['width'], $r['height'], $r['status'],
                json_encode($r['reasons'], JSON_UNESCAPED_UNICODE), $version, $userId, $now]);
        }
        return ['run_id' => $runId, 'status' => self::worst(array_column($clean, 'status')), 'version' => $version, 'checked_at' => self::iso($now), 'devices' => $clean];
    }

    /** Última rodada de uma oferta, com os motivos por aparelho. */
    public function latest(int $workspaceId, int $offerId): ?array
    {
        $st = $this->pdo->prepare('SELECT run_id FROM device_checks WHERE workspace_id = ? AND offer_id = ? ORDER BY created_at DESC, id DESC LIMIT 1');
        $st->execute([$workspaceId, $offerId]);
        $run = $st->fetchColumn();
        if (!$run) return null;
        $st = $this->pdo->prepare('SELECT device, width, height, status, reasons, version, created_at FROM device_checks WHERE run_id = ? AND workspace_id = ? AND offer_id = ? ORDER BY id');
        $st->execute([$run, $workspaceId, $offerId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $devices = array_map(fn($r) => [
            'device' => $r['device'], 'label' => Devices::label($r['device']),
            'width' => (int)$r['width'], 'height' => (int)$r['height'], 'status' => $r['status'],
            'reasons' => json_decode((string)$r['reasons'], true) ?: [],
        ], $rows);
        return [
            'run_id' => $run,
            'status' => self::worst(array_column($rows, 'status')),
            'version' => $rows[0]['version'] ?? null,
            'checked_at' => self::iso($rows[0]['created_at'] ?? null),
            'devices' => $devices,
        ];
    }

    /** Resumo da última rodada de várias ofertas de um workspace: [offer_id => {status, checked_at, version, bad, att}]. */
    public function summaries(int $workspaceId): array
    {
        $st = $this->pdo->prepare('SELECT offer_id, run_id, status, version, created_at FROM device_checks WHERE workspace_id = ? ORDER BY created_at DESC, id DESC');
        $st->execute([$workspaceId]);
        $out = [];
        $runOf = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $oid = (int)$r['offer_id'];
            if (!isset($runOf[$oid])) {
                $runOf[$oid] = $r['run_id'];
                $out[$oid] = ['status' => 'ok', 'checked_at' => self::iso($r['created_at']), 'version' => $r['version'], 'bad' => 0, 'att' => 0, 'devices' => 0];
            }
            if ($runOf[$oid] !== $r['run_id']) continue;
            $out[$oid]['devices']++;
            if ($r['status'] === 'bad') $out[$oid]['bad']++;
            if ($r['status'] === 'att') $out[$oid]['att']++;
            $out[$oid]['status'] = self::worst([$out[$oid]['status'], $r['status']]);
        }
        return $out;
    }

    /** Rodadas anteriores (mais recentes primeiro). */
    public function runs(int $workspaceId, int $offerId, int $limit = 20): array
    {
        $st = $this->pdo->prepare('SELECT run_id, status, version, created_at FROM device_checks WHERE workspace_id = ? AND offer_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(500, $limit * 8)));
        $st->execute([$workspaceId, $offerId]);
        $runs = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = $r['run_id'];
            if (!isset($runs[$id])) {
                if (count($runs) >= $limit) break;
                $runs[$id] = ['run_id' => $id, 'status' => 'ok', 'version' => $r['version'], 'checked_at' => self::iso($r['created_at']), 'bad' => 0, 'att' => 0, 'ok' => 0];
            }
            $runs[$id][$r['status']]++;
            $runs[$id]['status'] = self::worst([$runs[$id]['status'], $r['status']]);
        }
        return array_values($runs);
    }
}
