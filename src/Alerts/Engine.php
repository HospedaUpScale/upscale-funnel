<?php

namespace App\Alerts;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Motor de alertas do upScale 2.0 (frente 5).
 *
 * Roda a cada 5 minutos (scripts/alerts-run.php). Para cada regra ligada:
 *  1. confere se as tabelas de que ela depende existem (senão: "aguardando dados", sem erro);
 *  2. avalia a regra e recebe os achados de agora;
 *  3. achado novo → alerta "aberto" (crítico também vai para o time pelo Notifier);
 *     achado que continua → atualiza a última vez e soma a contagem;
 *     alerta aberto/visto cuja condição sumiu → "resolvido" por "sistema".
 * Alerta resolvido à mão não reabre durante o silêncio (padrão 6 h), mesmo se a condição seguir.
 * Uma regra que falha não derruba as outras: o erro fica em alert_rules.last_message.
 */
class Engine
{
    public const SYSTEM = 'sistema';
    public const DEFAULT_SILENCE_MIN = 360;

    /** @var array<string, Rule> */
    private array $rules = [];
    private Notifier $notifier;
    /** @var callable|null */
    private $http;

    /**
     * @param Rule[]|null $rules null = regras padrão
     */
    public function __construct(private PDO $pdo, private array $config = [], ?Notifier $notifier = null, ?callable $http = null, ?array $rules = null)
    {
        foreach ($rules ?? self::defaultRules() as $r) $this->rules[$r->key()] = $r;
        $this->notifier = $notifier ?? new Notifier($config);
        $this->http = $http;
    }

    /** @return Rule[] */
    public static function defaultRules(): array
    {
        return [
            new Rules\PixFailingRule(),
            new Rules\RaffleWebhookStoppedRule(),
            new Rules\RaffleQuotasNotConfirmedRule(),
            new Rules\PageDownRule(),
            new Rules\AcceptanceBelowPortfolioRule(),
            new Rules\RevenueDropRule(),
            new Rules\PixTestOnRule(),
            new Rules\InvoiceOverdueRule(),
            new Rules\NoContactRule(),
        ];
    }

    /** @return array<string, Rule> */
    public function rules(): array
    {
        return $this->rules;
    }

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function silenceMinutes(): int
    {
        $v = $this->config['alerts']['silence_minutes'] ?? getenv('ALERTS_SILENCE_MINUTES');
        return is_numeric($v) ? max(0, (int)$v) : self::DEFAULT_SILENCE_MIN;
    }

    /** Cria no banco as regras que ainda não existem, com os valores padrão. */
    public function syncRules(): void
    {
        $have = array_flip($this->pdo->query('SELECT rule_key FROM alert_rules')->fetchAll(PDO::FETCH_COLUMN));
        $ins = $this->pdo->prepare('INSERT INTO alert_rules (rule_key, name, severity, params, is_active, updated_at) VALUES (?, ?, ?, ?, 1, ?)');
        foreach ($this->rules as $k => $r) {
            if (isset($have[$k])) continue;
            $ins->execute([$k, $r->name(), $r->defaultSeverity(), json_encode($r->defaults()), gmdate('Y-m-d H:i:s')]);
        }
    }

    /** Linhas de alert_rules indexadas pela chave. */
    private function ruleRows(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT * FROM alert_rules')->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['rule_key']] = $r;
        return $out;
    }

    /** Regras para a aba Regras do painel. */
    public function listRules(): array
    {
        $this->syncRules();
        $rows = $this->ruleRows();
        $out = [];
        foreach ($this->rules as $k => $r) {
            $row = $rows[$k] ?? [];
            $out[] = [
                'key'          => $k,
                'name'         => $r->name(),
                'description'  => $r->description(),
                'severity'     => in_array($row['severity'] ?? '', Rule::SEVERITIES, true) ? $row['severity'] : $r->defaultSeverity(),
                'default_severity' => $r->defaultSeverity(),
                'is_active'    => (bool)(int)($row['is_active'] ?? 1),
                'params'       => $r->normalizeParams(json_decode((string)($row['params'] ?? ''), true) ?: []),
                'spec'         => $r->paramSpec(),
                'needs'        => $r->requiredTables(),
                'last_run_at'  => self::iso($row['last_run_at'] ?? null),
                'last_status'  => $row['last_status'] ?? null,
                'last_message' => $row['last_message'] ?? null,
                'updated_by'   => $row['updated_by'] ?? null,
            ];
        }
        return $out;
    }

    /**
     * Salva ligado/desligado, gravidade e parâmetros de uma regra.
     * Desligar resolve sozinho os alertas abertos dela.
     */
    public function saveRule(string $key, array $in, string $by): array
    {
        if (!isset($this->rules[$key])) throw new \InvalidArgumentException('Regra não encontrada.');
        $this->syncRules();
        $rule = $this->rules[$key];
        $row = $this->ruleRows()[$key];
        $params = $rule->normalizeParams(array_merge(json_decode((string)($row['params'] ?? ''), true) ?: [], (array)($in['params'] ?? [])));
        $severity = (string)($in['severity'] ?? $row['severity']);
        if (!in_array($severity, Rule::SEVERITIES, true)) throw new \InvalidArgumentException('Gravidade inválida.');
        $active = array_key_exists('is_active', $in) ? (filter_var($in['is_active'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0) : (int)$row['is_active'];
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare('UPDATE alert_rules SET severity = ?, params = ?, is_active = ?, updated_by = ?, updated_at = ? WHERE rule_key = ?')
            ->execute([$severity, json_encode($params), $active, mb_substr($by, 0, 190), $now, $key]);
        if (!$active) {
            $this->pdo->prepare("UPDATE alerts SET status = 'resolvido', resolved_by = ?, resolved_at = ? WHERE rule_key = ? AND status <> 'resolvido'")
                ->execute([self::SYSTEM, $now, $key]);
        } elseif ($severity !== $row['severity']) {
            $this->pdo->prepare("UPDATE alerts SET severity = ? WHERE rule_key = ? AND status <> 'resolvido'")->execute([$severity, $key]);
        }
        foreach ($this->listRules() as $r) if ($r['key'] === $key) return $r;
        return [];
    }

    /**
     * Uma rodada completa.
     * @param string[]|null $only rodar só estas regras
     * @return array{opened: int, updated: int, resolved: int, notified: int, rules: array<string, array{status: string, message: string, found: int}>}
     */
    public function run(?DateTimeImmutable $now = null, ?array $only = null): array
    {
        $now = ($now ?? self::now())->setTimezone(new DateTimeZone('UTC'));
        $nowSql = $now->format('Y-m-d H:i:s');
        $this->syncRules();
        $rows = $this->ruleRows();
        $sum = ['opened' => 0, 'updated' => 0, 'resolved' => 0, 'notified' => 0, 'rules' => []];
        $toNotify = [];

        foreach ($this->rules as $key => $rule) {
            if ($only !== null && !in_array($key, $only, true)) continue;
            $row = $rows[$key];
            $ctx = new Context($this->pdo, $now, $this->config, $this->http);
            $ctx->state = json_decode((string)($row['state'] ?? ''), true) ?: [];

            if (!(int)$row['is_active']) {
                $sum['resolved'] += $this->resolveMissing($key, [], null, $nowSql);
                $this->mark($key, $nowSql, 'desligada', 'Desligada pelo time.', null);
                $sum['rules'][$key] = ['status' => 'desligada', 'message' => 'Desligada pelo time.', 'found' => 0];
                continue;
            }
            $missing = array_values(array_filter($rule->requiredTables(), fn($t) => !$ctx->tableExists($t)));
            if ($missing) {
                $msg = 'Aguardando dados: tabela ' . implode(', ', $missing) . ' ainda não existe.';
                $this->mark($key, $nowSql, 'sem_dados', $msg, null);
                $sum['rules'][$key] = ['status' => 'sem_dados', 'message' => $msg, 'found' => 0];
                continue;
            }

            try {
                $params = $rule->normalizeParams(json_decode((string)($row['params'] ?? ''), true) ?: []);
                $res = $rule->evaluate($ctx, $params);
                if (!$res instanceof RuleResult) $res = new RuleResult($res, null);
                $severity = in_array($row['severity'], Rule::SEVERITIES, true) ? $row['severity'] : $rule->defaultSeverity();

                $this->pdo->beginTransaction();
                $keys = [];
                foreach ($res->findings as $f) {
                    $dk = self::dedupeKey($key, $f['workspace_id'] ?? null, (string)($f['key'] ?? ''));
                    if (isset($keys[$dk])) continue;
                    $keys[$dk] = true;
                    $r = $this->upsert($key, $dk, $f, $severity, $nowSql);
                    if ($r === 'opened') {
                        $sum['opened']++;
                        if ($severity === 'critico') $toNotify[] = $dk;
                    } elseif ($r === 'updated') {
                        $sum['updated']++;
                    }
                }
                $sum['resolved'] += $this->resolveMissing($key, array_keys($keys), $res->covered, $nowSql);
                $this->pdo->commit();

                $n = count($keys);
                $msg = $n ? $n . ($n === 1 ? ' alerta ativo.' : ' alertas ativos.') : 'Tudo certo.';
                $this->mark($key, $nowSql, 'ok', $msg, $ctx->state);
                $sum['rules'][$key] = ['status' => 'ok', 'message' => $msg, 'found' => $n];
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                $msg = 'Erro ao checar: ' . mb_substr($e->getMessage(), 0, 400);
                $this->mark($key, $nowSql, 'erro', $msg, null);
                $sum['rules'][$key] = ['status' => 'erro', 'message' => $msg, 'found' => 0];
            }
        }

        if ($toNotify) $sum['notified'] = $this->notify($toNotify, $nowSql);
        return $sum;
    }

    public static function dedupeKey(string $rule, ?int $workspaceId, string $suffix = ''): string
    {
        return $rule . ':' . (int)$workspaceId . ($suffix !== '' ? ':' . $suffix : '');
    }

    /** @return 'opened'|'updated'|'silenced' */
    private function upsert(string $rule, string $dk, array $f, string $severity, string $now): string
    {
        $st = $this->pdo->prepare("SELECT id FROM alerts WHERE dedupe_key = ? AND status <> 'resolvido' ORDER BY id DESC LIMIT 1");
        $st->execute([$dk]);
        $id = $st->fetchColumn();
        $title = mb_substr((string)$f['title'], 0, 255);
        $detail = mb_substr((string)($f['detail'] ?? ''), 0, 1000);
        $label = mb_substr((string)($f['action_label'] ?? ''), 0, 60) ?: null;
        $url = mb_substr((string)($f['action_url'] ?? ''), 0, 500) ?: null;
        if ($id) {
            $this->pdo->prepare('UPDATE alerts SET title = ?, detail = ?, severity = ?, action_label = ?, action_url = ?, last_seen_at = ?, occurrences = occurrences + 1 WHERE id = ?')
                ->execute([$title, $detail, $severity, $label, $url, $now, $id]);
            return 'updated';
        }
        $silence = $this->silenceMinutes();
        if ($silence > 0) {
            $st = $this->pdo->prepare("SELECT 1 FROM alerts WHERE dedupe_key = ? AND status = 'resolvido' AND resolved_by <> ? AND resolved_at >= ? LIMIT 1");
            $st->execute([$dk, self::SYSTEM, gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') - $silence * 60)]);
            if ($st->fetchColumn()) return 'silenced';
        }
        $this->pdo->prepare("INSERT INTO alerts (rule_key, workspace_id, title, detail, severity, status, dedupe_key, action_label, action_url, occurrences, first_seen_at, last_seen_at, created_at)
            VALUES (?, ?, ?, ?, ?, 'aberto', ?, ?, ?, 1, ?, ?, ?)")
            ->execute([$rule, $f['workspace_id'] ?? null, $title, $detail, $severity, $dk, $label, $url, $now, $now, $now]);
        return 'opened';
    }

    /**
     * Resolve os alertas abertos/vistos da regra que não apareceram nesta rodada.
     * @param string[]|null $covered só estas chaves foram conferidas (null = todas)
     */
    private function resolveMissing(string $rule, array $present, ?array $covered, string $now): int
    {
        $st = $this->pdo->prepare("SELECT id, dedupe_key FROM alerts WHERE rule_key = ? AND status <> 'resolvido'");
        $st->execute([$rule]);
        $present = array_flip($present);
        $cov = $covered === null ? null : array_flip($covered);
        $ids = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
            if (isset($present[$a['dedupe_key']])) continue;
            if ($cov !== null && !isset($cov[$a['dedupe_key']])) continue;
            $ids[] = (int)$a['id'];
        }
        if (!$ids) return 0;
        $this->pdo->prepare("UPDATE alerts SET status = 'resolvido', resolved_by = ?, resolved_at = ? WHERE id IN (" . implode(',', $ids) . ')')
            ->execute([self::SYSTEM, $now]);
        return count($ids);
    }

    private function mark(string $rule, string $now, string $status, string $msg, ?array $state): void
    {
        if ($state === null) {
            $this->pdo->prepare('UPDATE alert_rules SET last_run_at = ?, last_status = ?, last_message = ? WHERE rule_key = ?')
                ->execute([$now, $status, mb_substr($msg, 0, 500), $rule]);
        } else {
            $this->pdo->prepare('UPDATE alert_rules SET last_run_at = ?, last_status = ?, last_message = ?, state = ? WHERE rule_key = ?')
                ->execute([$now, $status, mb_substr($msg, 0, 500), json_encode($state), $rule]);
        }
    }

    /** Manda os críticos recém-abertos para o time e marca notified_at. */
    private function notify(array $dedupeKeys, string $now): int
    {
        if (!$this->notifier->enabled()) return 0;
        $in = implode(',', array_fill(0, count($dedupeKeys), '?'));
        $st = $this->pdo->prepare("SELECT a.*, w.name AS workspace_name FROM alerts a LEFT JOIN workspaces w ON w.id = a.workspace_id
            WHERE a.dedupe_key IN ($in) AND a.status = 'aberto' AND a.notified_at IS NULL");
        $st->execute($dedupeKeys);
        $sent = 0;
        $upd = $this->pdo->prepare('UPDATE alerts SET notified_at = ? WHERE id = ?');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
            if ($this->notifier->send($a)) {
                $upd->execute([$now, $a['id']]);
                $sent++;
            }
        }
        return $sent;
    }

    /** Data do banco (UTC) em ISO 8601 com fuso, para o painel mostrar na hora local. */
    public static function iso(?string $v): ?string
    {
        if (!$v) return null;
        $t = strtotime($v . ' UTC');
        return $t ? gmdate('Y-m-d\TH:i:s\Z', $t) : null;
    }
}
