<?php

namespace App\Campaigns;

use PDO;

/**
 * Fluxo de ofertas da campanha: etapas em sequência, cada uma com um upsell e (opcional) um downsell.
 *
 *   Etapa 1: upsell 1 ──comprou──▶ Etapa 2 ...
 *                └─recusou─▶ downsell 1 ──▶ Etapa 2 ...
 *
 * Quando "nunca repetir" está ligado, o comprador (reconhecido pelo CPF ou telefone da venda) nunca
 * vê a mesma oferta duas vezes: numa compra nova ele começa na primeira oferta que ainda não viu.
 * Viu todas → vai direto para os números (sem oferta).
 *
 * Teste A/B (migração 0053, tabela flow_variants): um passo pode ter duas ofertas dividindo os compradores
 * por peso. A escolha é determinística por comprador (hash do pedido): o mesmo pedido sempre cai na mesma
 * oferta, em todas as páginas do fluxo. `steps` continua guardando a oferta principal de cada passo, então
 * quem não conhece variantes (painel antigo) segue funcionando.
 *
 * Regras de entrada (offer_flows.rules): ticket mínimo da compra da rifa e horário (Brasília).
 */
final class OfferFlow
{
    public const MAX_STEPS = 5;
    public const ROLES = ['upsell', 'downsell'];
    public const TZ = 'America/Sao_Paulo';

    /** Fluxo salvo (publicado) da campanha (ativo ou não), ou null. */
    public static function load(PDO $pdo, int $workspaceId, int $campaignId): ?array
    {
        try {
            $st = $pdo->prepare('SELECT * FROM offer_flows WHERE workspace_id = ? AND campaign_id = ? LIMIT 1');
            $st->execute([$workspaceId, $campaignId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return null; // banco ainda sem a migração 0039
        }
        if (!$row) return null;
        $steps = json_decode((string)$row['steps'], true);
        $steps = self::normalizeSteps(is_array($steps) ? $steps : []);
        return [
            'id' => (int)$row['id'],
            'campaign_id' => (int)$row['campaign_id'],
            'steps' => $steps,
            'no_repeat' => (bool)$row['no_repeat'],
            'is_active' => (bool)$row['is_active'],
            'community' => Community::decode($row['community'] ?? null),
            'community_slug' => (string)($row['community_slug'] ?? ''),
            'rules' => self::normalizeRules(json_decode((string)($row['rules'] ?? ''), true)),
            'variants' => self::loadVariants($pdo, (int)$row['id'], $steps),
        ];
    }

    /**
     * Fluxo ativo e com ao menos uma etapa, ou null (a campanha segue com a oferta única de antes).
     * Com teste A/B, o fluxo volta já resolvido para o comprador: $buyerSeed (ver buyerSeed()) ou,
     * sem ele, o pedido do link aberto (?token= da página da oferta).
     */
    public static function active(PDO $pdo, int $workspaceId, int $campaignId, ?string $buyerSeed = null): ?array
    {
        $flow = self::load($pdo, $workspaceId, $campaignId);
        if (!$flow || !$flow['is_active'] || !$flow['steps']) return null;
        if (!$flow['variants']) return $flow;
        return self::resolve($flow, $buyerSeed ?? self::requestSeed($pdo, $workspaceId));
    }

    /** @return list<array{upsell:int, downsell:?int}> */
    public static function normalizeSteps(array $steps): array
    {
        $out = [];
        foreach ($steps as $s) {
            if (!is_array($s)) continue;
            $up = (int)($s['upsell'] ?? 0);
            if ($up <= 0) continue;
            $down = (int)($s['downsell'] ?? 0);
            $out[] = ['upsell' => $up, 'downsell' => $down > 0 ? $down : null];
            if (count($out) >= self::MAX_STEPS) break;
        }
        return $out;
    }

    /** Sequência linear: upsell 1, downsell 1, upsell 2, downsell 2... */
    public static function sequence(array $flow): array
    {
        $seq = [];
        foreach ($flow['steps'] as $i => $s) {
            $seq[] = ['offer_id' => $s['upsell'], 'role' => 'upsell', 'step' => $i];
            if ($s['downsell']) $seq[] = ['offer_id' => $s['downsell'], 'role' => 'downsell', 'step' => $i];
        }
        return $seq;
    }

    /** Ofertas da campanha que podem ser exibidas (publicadas e ativas). @return int[] */
    public static function servableIds(PDO $pdo, int $workspaceId, int $campaignId): array
    {
        $st = $pdo->prepare('SELECT id FROM upsell_offers WHERE workspace_id = ? AND campaign_id = ? AND is_published = 1 AND is_active = 1');
        $st->execute([$workspaceId, $campaignId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Identifica o comprador entre compras (CPF; sem CPF, telefone), sem guardar o dado em claro.
     * HMAC com chave secreta (BUYER_HASH_SECRET; sem ela, WEBHOOK_SECRET ou POSTBACK_SECRET): sem a chave,
     * não dá para descobrir o CPF testando os ~10^9 CPFs possíveis, como dava com o SHA-256 simples.
     */
    public static function customerKey(array $card, ?string $secret = null): ?string
    {
        $id = self::customerId($card);
        if ($id === null) return null;
        $secret ??= self::secret();
        return hash_hmac('sha256', $id, $secret !== '' ? $secret : 'upscale-buyer-v1');
    }

    /**
     * Chave antiga (SHA-256 sem segredo), só para ler o que foi gravado antes da troca: o comprador
     * não volta a ver ofertas que já viu. Nada novo é gravado com ela.
     */
    public static function legacyCustomerKey(array $card): ?string
    {
        $id = self::customerId($card);
        return $id === null ? null : hash('sha256', $id);
    }

    private static function customerId(array $card): ?string
    {
        $cpf = preg_replace('/\D/', '', (string)($card['customer_cpf'] ?? ''));
        if (strlen($cpf) === 11) return 'cpf:' . $cpf;
        $phone = preg_replace('/\D/', '', (string)($card['customer_phone'] ?? ''));
        if (strlen($phone) >= 12 && str_starts_with($phone, '55')) $phone = substr($phone, 2);
        if (strlen($phone) >= 10) return 'tel:' . $phone;
        return null;
    }

    private static function secret(): string
    {
        foreach (['BUYER_HASH_SECRET', 'WEBHOOK_SECRET', 'POSTBACK_SECRET'] as $k) {
            $v = trim((string)\App\Support\Env::get($k, ''), " \t\n\r\0\x0B\"'");
            if ($v !== '') return $v;
        }
        return '';
    }

    /** Mesma pessoa: com CPF dos dois lados vale o CPF; senão, o telefone (sem o 55). */
    private static function samePerson(string $cpfA, string $phoneA, string $cpfB, string $phoneB): bool
    {
        $c = fn($v) => preg_replace('/\D/', '', $v);
        $p = function ($v) { $d = preg_replace('/\D/', '', $v); return (strlen($d) >= 12 && str_starts_with($d, '55')) ? substr($d, 2) : $d; };
        if (strlen($c($cpfA)) === 11 && strlen($c($cpfB)) === 11) return $c($cpfA) === $c($cpfB);
        return strlen($p($phoneA)) >= 10 && $p($phoneA) === $p($phoneB);
    }

    /** @return int[] ofertas que este comprador já viu */
    public static function seen(PDO $pdo, int $workspaceId, ?string $customerKey, ?string $legacyKey = null): array
    {
        if (!$customerKey) return [];
        try {
            $keys = array_values(array_unique(array_filter([$customerKey, $legacyKey])));
            $st = $pdo->prepare('SELECT DISTINCT offer_id FROM offer_views WHERE workspace_id = ? AND customer_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')');
            $st->execute(array_merge([$workspaceId], $keys));
            return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        } catch (\PDOException $e) {
            return [];
        }
    }

    public static function markSeen(PDO $pdo, int $workspaceId, ?string $customerKey, int $offerId): void
    {
        if (!$customerKey || $offerId <= 0) return;
        try {
            $st = $pdo->prepare('SELECT 1 FROM offer_views WHERE workspace_id = ? AND customer_key = ? AND offer_id = ? LIMIT 1');
            $st->execute([$workspaceId, $customerKey, $offerId]);
            if ($st->fetchColumn()) return;
            $pdo->prepare('INSERT INTO offer_views (workspace_id, customer_key, offer_id) VALUES (?, ?, ?)')->execute([$workspaceId, $customerKey, $offerId]);
        } catch (\PDOException $e) {
            // visualização concorrente já registrada (chave única) ou banco sem a migração
        }
    }

    /**
     * Primeira oferta a mostrar numa compra nova, ou null (já viu todas, ou as regras do funil
     * não deixam: fora do horário ou compra abaixo do ticket mínimo → vai para os números).
     * $ticket = valor da compra da rifa (null = desconhecido, a regra de ticket não se aplica).
     */
    public static function entry(array $flow, array $servable, array $seen, ?float $ticket = null, ?\DateTimeInterface $now = null, int $priorPurchases = 0): ?int
    {
        if (!self::rulesAllow($flow, $ticket, $now)) return null;
        if (self::perPurchase($flow)) {
            // Um passo por compra: a compra N mostra só o passo N. Sem passo para esta compra → sem oferta.
            $step = max(0, $priorPurchases);
            if (!isset($flow['steps'][$step])) return null;
            $seq = array_values(array_filter(self::sequence($flow), fn($i) => $i['step'] === $step));
            return self::firstFrom($seq, 0, $flow, $servable, $seen, 0);
        }
        return self::firstFrom(self::sequence($flow), 0, $flow, $servable, $seen, 0);
    }

    /**
     * Próxima oferta depois da atual.
     * $outcome 'accepted' (pagou) pula o downsell da etapa; 'declined' vai para o downsell da etapa (se houver).
     */
    public static function next(array $flow, int $currentOfferId, string $outcome, array $servable, array $seen): ?int
    {
        $seq = self::sequence($flow);
        $pos = null;
        foreach ($seq as $i => $item) {
            if ($item['offer_id'] === $currentOfferId) { $pos = $i; break; }
        }
        if ($pos === null) {
            // A oferta atual é a outra variante do teste A/B deste passo (o comprador entrou por ela).
            $loc = self::variantLocation($flow, $currentOfferId);
            if ($loc) {
                foreach ($seq as $i => $item) {
                    if ($item['step'] === $loc[0] && $item['role'] === $loc[1]) { $pos = $i; break; }
                }
            }
        }
        if ($pos === null) return null;
        $cur = $seq[$pos];
        if (self::perPurchase($flow)) {
            // Um passo por compra: pagou → fim do funil (comunidade); recusou o upsell → downsell do mesmo passo.
            if ($outcome !== 'declined' || $cur['role'] !== 'upsell') return null;
            $down = array_values(array_filter($seq, fn($i) => $i['step'] === $cur['step'] && $i['role'] === 'downsell'));
            return self::firstFrom($down, 0, $flow, $servable, $seen, $currentOfferId);
        }
        $start = count($seq);
        foreach ($seq as $i => $item) {
            if ($i <= $pos) continue;
            $temDownAqui = $outcome === 'declined' && $cur['role'] === 'upsell' && $item['step'] === $cur['step'] && $item['role'] === 'downsell';
            if ($temDownAqui || $item['step'] > $cur['step']) { $start = $i; break; }
        }
        return self::firstFrom($seq, $start, $flow, $servable, $seen, $currentOfferId);
    }

    private static function firstFrom(array $seq, int $start, array $flow, array $servable, array $seen, int $exclude): ?int
    {
        for ($i = $start, $n = count($seq); $i < $n; $i++) {
            // A oferta sorteada para o comprador; se ela não puder ser exibida, a outra variante do passo.
            $cands = [$seq[$i]['offer_id']];
            foreach (self::alternatives($flow, $seq[$i]['step'], $seq[$i]['role']) as $alt) {
                if (!in_array($alt, $cands, true)) $cands[] = $alt;
            }
            foreach ($cands as $id) {
                if ($id === $exclude || !in_array($id, $servable, true)) continue;
                if (!empty($flow['no_repeat']) && in_array($id, $seen, true)) continue;
                return $id;
            }
        }
        return null;
    }

    /* ─────────────── Teste A/B ─────────────── */

    /**
     * Semente do comprador para o sorteio da variante: o número do pedido da rifa (o mesmo no webhook e
     * nas páginas) ou, sem ele, o token do link da compra.
     */
    public static function buyerSeed(?string $externalOrderId, ?string $token = null): ?string
    {
        $ext = trim((string)$externalOrderId);
        if ($ext !== '') return 'pedido:' . $ext;
        $tok = trim((string)$token);
        return $tok !== '' ? 'token:' . $tok : null;
    }

    /** Semente do pedido do link aberto (?token=), para a página da oferta. */
    public static function requestSeed(PDO $pdo, int $workspaceId): ?string
    {
        $tok = trim((string)($_GET['token'] ?? ''));
        if ($tok === '' || !preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $tok)) return null;
        try {
            $st = $pdo->prepare('SELECT external_order_id FROM order_access_tokens WHERE token = ? AND workspace_id = ? LIMIT 1');
            $st->execute([$tok, $workspaceId]);
            $ext = $st->fetchColumn();
        } catch (\PDOException $e) {
            return null;
        }
        if ($ext === false) return null;
        return self::buyerSeed((string)$ext, $tok);
    }

    /**
     * Sorteio determinístico: o mesmo comprador (semente) e o mesmo passo ($salt) sempre dão a mesma oferta.
     * @param list<array{offer_id:int, weight:int}> $options
     */
    public static function pickVariant(array $options, string $seed, string $salt = ''): int
    {
        $total = 0;
        foreach ($options as $o) $total += max(0, (int)$o['weight']);
        if ($total <= 0) return (int)($options[0]['offer_id'] ?? 0);
        $h = hexdec(substr(hash('sha256', $salt . '|' . $seed), 0, 8)) % $total;
        $acc = 0;
        foreach ($options as $o) {
            $acc += max(0, (int)$o['weight']);
            if ($h < $acc) return (int)$o['offer_id'];
        }
        return (int)$options[count($options) - 1]['offer_id'];
    }

    /** Troca a oferta de cada passo com teste A/B pela variante deste comprador. Sem semente: oferta principal. */
    public static function resolve(array $flow, ?string $seed): array
    {
        if ($seed === null || $seed === '' || empty($flow['variants'])) return $flow;
        foreach ($flow['variants'] as $i => $roles) {
            if (!isset($flow['steps'][$i])) continue;
            foreach ($roles as $role => $opts) {
                if (!$flow['steps'][$i][$role]) continue;
                $flow['steps'][$i][$role] = self::pickVariant($opts, $seed, ($flow['id'] ?? 0) . '|' . $i . '|' . $role);
            }
        }
        return $flow;
    }

    /** @return int[] todas as ofertas que dividem o passo (inclui a principal) */
    public static function alternatives(array $flow, int $step, string $role): array
    {
        return array_map(fn($o) => (int)$o['offer_id'], $flow['variants'][$step][$role] ?? []);
    }

    /** [passo, papel] em que a oferta aparece como variante, ou null. */
    public static function variantLocation(array $flow, int $offerId): ?array
    {
        foreach ($flow['variants'] ?? [] as $i => $roles) {
            foreach ($roles as $role => $opts) {
                foreach ($opts as $o) if ((int)$o['offer_id'] === $offerId) return [(int)$i, $role];
            }
        }
        return null;
    }

    /** Variantes publicadas, agrupadas por passo e papel. Sem a migração 0053: nenhuma. */
    public static function loadVariants(PDO $pdo, int $flowId, array $steps): array
    {
        try {
            $st = $pdo->prepare('SELECT step_index, role, offer_id, weight FROM flow_variants WHERE flow_id = ? ORDER BY step_index, role, id');
            $st->execute([$flowId]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return [];
        }
        $groups = [];
        foreach ($rows as $r) {
            $groups[(int)$r['step_index']][(string)$r['role']][] = ['offer_id' => (int)$r['offer_id'], 'weight' => (int)$r['weight']];
        }
        return self::validVariants($groups, $steps);
    }

    /**
     * Só valem grupos com 2+ ofertas diferentes, peso positivo e que incluem a oferta principal do passo
     * (se o painel antigo trocou a oferta do passo, o teste daquele passo deixa de valer sozinho).
     */
    public static function validVariants(array $groups, array $steps): array
    {
        $out = [];
        foreach ($groups as $i => $roles) {
            $i = (int)$i;
            if (!isset($steps[$i]) || !is_array($roles)) continue;
            foreach ($roles as $role => $opts) {
                if (!in_array($role, self::ROLES, true) || !is_array($opts)) continue;
                $primary = $steps[$i][$role] ?? null;
                if (!$primary) continue;
                $clean = [];
                $ids = [];
                foreach ($opts as $o) {
                    $id = (int)($o['offer_id'] ?? 0);
                    $w = (int)($o['weight'] ?? 0);
                    if ($id <= 0 || $w <= 0 || in_array($id, $ids, true)) continue;
                    $ids[] = $id;
                    $clean[] = ['offer_id' => $id, 'weight' => $w];
                }
                if (count($clean) >= 2 && in_array((int)$primary, $ids, true)) $out[$i][$role] = $clean;
            }
        }
        return $out;
    }

    /* ─────────────── Regras de entrada ─────────────── */

    /** @return array{min_ticket: ?float, hours: ?array{from:string, to:string}, per_purchase: bool} */
    public static function normalizeRules($rules): array
    {
        $rules = is_array($rules) ? $rules : [];
        $min = $rules['min_ticket'] ?? null;
        $min = ($min === null || $min === '') ? null : round((float)str_replace(',', '.', (string)$min), 2);
        if ($min !== null && ($min <= 0 || $min > 1000000)) $min = null;
        $hours = null;
        $h = $rules['hours'] ?? null;
        if (is_array($h)) {
            $from = self::hhmm($h['from'] ?? '');
            $to = self::hhmm($h['to'] ?? '');
            if ($from !== null && $to !== null && $from !== $to) $hours = ['from' => $from, 'to' => $to];
        }
        $perPurchase = filter_var($rules['per_purchase'] ?? false, FILTER_VALIDATE_BOOLEAN);
        return ['min_ticket' => $min, 'hours' => $hours, 'per_purchase' => $perPurchase];
    }

    /** Modo "um passo por compra": 1ª compra do comprador → passo 1, 2ª → passo 2... */
    public static function perPurchase(array $flow): bool
    {
        return self::normalizeRules($flow['rules'] ?? null)['per_purchase'];
    }

    public const PURCHASE_GAP_MINUTES = 20;

    /**
     * Passo do funil desta compra no modo "um passo por compra" (0 = passo 1), ou null = sem oferta.
     * Conta as compras pagas anteriores do comprador no workspace (CPF ou telefone). Compras feitas
     * a menos de $gapMinutes da anterior não abrem passo novo: a compra atual, se estiver nessa janela,
     * fica sem oferta (o comprador volta para os números na rifa). O mesmo pedido reenviado não conta.
     */
    public static function purchaseStep(PDO $pdo, int $workspaceId, ?string $cpf, ?string $phone, string $currentOrderId, int $gapMinutes = self::PURCHASE_GAP_MINUTES): ?int
    {
        $conds = [];
        $args = [$workspaceId];
        if (strlen(preg_replace('/\D/', '', (string)$cpf)) === 11) { $conds[] = 'customer_cpf = ?'; $args[] = (string)$cpf; }
        $digits = preg_replace('/\D/', '', (string)$phone);
        if (strlen($digits) >= 8) { $conds[] = 'customer_phone LIKE ?'; $args[] = '%' . substr($digits, -8); }
        if (!$conds) return 0;
        try {
            $now = strtotime((string)$pdo->query('SELECT CURRENT_TIMESTAMP')->fetchColumn()) ?: time();
            $st = $pdo->prepare('SELECT external_order_id, customer_cpf, customer_phone, created_at FROM order_access_tokens
                WHERE workspace_id = ? AND is_paid = 1 AND (' . implode(' OR ', $conds) . ')');
            $st->execute($args);
        } catch (\PDOException $e) {
            return 0;
        }
        $times = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $order = (string)($r['external_order_id'] ?? '');
            if ($order === '' || $order === $currentOrderId) continue;
            if (!self::samePerson((string)$cpf, (string)$phone, (string)($r['customer_cpf'] ?? ''), (string)($r['customer_phone'] ?? ''))) continue;
            $t = strtotime((string)$r['created_at']) ?: 0;
            $times[$order] = isset($times[$order]) ? min($times[$order], $t) : $t;
        }
        if (!$times) return 0;
        sort($times);
        $gap = max(0, $gapMinutes) * 60;
        if ($now - end($times) < $gap) return null; // comprou de novo em menos de 20 min: sem oferta
        $sessions = 0;
        $last = null;
        foreach ($times as $t) {
            if ($last === null || $t - $last >= $gap) $sessions++;
            $last = $t;
        }
        return $sessions;
    }

    private static function hhmm($v): ?string
    {
        return preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', (string)$v) ? (string)$v : null;
    }

    /** As regras deixam este comprador entrar no funil agora? */
    public static function rulesAllow(array $flow, ?float $ticket = null, ?\DateTimeInterface $now = null): bool
    {
        $rules = self::normalizeRules($flow['rules'] ?? null);
        if ($rules['min_ticket'] !== null && $ticket !== null && $ticket < $rules['min_ticket']) return false;
        if ($rules['hours'] !== null) {
            $now = $now ?? new \DateTimeImmutable('now');
            $local = \DateTimeImmutable::createFromInterface($now)->setTimezone(new \DateTimeZone(self::TZ))->format('H:i');
            ['from' => $from, 'to' => $to] = $rules['hours'];
            $inside = $from < $to ? ($local >= $from && $local < $to) : ($local >= $from || $local < $to);
            if (!$inside) return false;
        }
        return true;
    }
}
