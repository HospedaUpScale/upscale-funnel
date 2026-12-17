<?php

namespace App\Onboarding;

use App\Billing\Billing;
use App\Partners\Partners;
use App\Repositories\WorkspaceRepository;
use PDO;

/**
 * Implantação de cliente em uma tela: cria o cliente com tudo o que a operação precisa
 * (token de API, subdomínio das ofertas, plano de cobrança, parceiro, ficha do CRM e a campanha
 * que a primeira ação da rifa liga sozinha) e monta o "kit" — a mensagem pronta para a plataforma
 * da rifa fazer o apontamento e a integração — com a conferência ao vivo de cada etapa.
 */
final class ClientOnboarding
{
    public const SERVER_IP = '179.198.96.35';
    public const TARGET_HOST = 'upscalefunnel.site';
    public const PLATFORMS = [
        'sorteamos' => 'Sorteamos',
        'incrivel'  => 'Incrível Tech',
        'conrado'   => 'Conrado Tech',
        'atlas'     => 'Atlas Tech',
        'custom'    => 'Outra',
    ];

    /** "https://www.Betinho.com.br/x" → "betinho.com.br" */
    public static function host(string $v): string
    {
        $v = strtolower(trim($v));
        if ($v === '') return '';
        if (!str_contains($v, '://')) $v = 'https://' . $v;
        $h = rtrim((string)(parse_url($v, PHP_URL_HOST) ?: ''), '.');
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }

    /** Subdomínio das ofertas sugerido a partir do site da rifa. */
    public static function offerHost(string $site, string $sub = 'oferta'): string
    {
        $h = self::host($site);
        if ($h === '') return '';
        return str_starts_with($h, $sub . '.') ? $h : $sub . '.' . $h;
    }

    /**
     * @param array{name:string, platform?:string, site?:string, offer_domain?:string, commission_pct?:mixed,
     *   collection_method?:string, billing_cycle?:string, partner_id?:mixed, contact_name?:string, contact_whatsapp?:string} $in
     * @return array{workspace_id:int, api_token:string, offer_domain:string}
     */
    public static function create(PDO $pdo, array $in, ?int $userId = null): array
    {
        $name = trim((string)($in['name'] ?? ''));
        if (mb_strlen($name) < 2) throw new \InvalidArgumentException('Informe o nome do cliente.');
        $platform = (string)($in['platform'] ?? 'sorteamos');
        if (!isset(self::PLATFORMS[$platform])) $platform = 'custom';
        $offer = self::host((string)($in['offer_domain'] ?? '')) ?: self::offerHost((string)($in['site'] ?? ''));
        if ($offer === '' || !filter_var($offer, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || substr_count($offer, '.') < 2) {
            throw new \InvalidArgumentException('Informe o site da rifa do cliente (ex.: betinhodograu.com.br).');
        }
        $st = $pdo->prepare('SELECT workspace_id FROM custom_domains WHERE domain = ?');
        $st->execute([$offer]);
        if ($st->fetchColumn()) throw new \DomainException('O domínio ' . $offer . ' já está ligado a outro cliente.');
        $pct = (float)str_replace(',', '.', (string)($in['commission_pct'] ?? 25));
        if ($pct <= 0 || $pct > 100) throw new \InvalidArgumentException('Comissão entre 0 e 100%.');
        $partnerId = (int)($in['partner_id'] ?? 0);

        $repo = new WorkspaceRepository($pdo);
        $slugBase = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name), '-')) ?: 'cliente';
        $slug = $slugBase;
        for ($i = 2; $repo->findBySlug($slug) && $i < 200; $i++) $slug = $slugBase . '-' . $i;
        $token = bin2hex(random_bytes(20));

        $pdo->beginTransaction();
        try {
            $ws = $repo->create([
                'parent_id' => null, 'type' => 'merchant', 'name' => $name, 'slug' => $slug,
                'custom_domain' => $offer, 'document' => null,
                'api_token_hash' => hash('sha256', $token), 'admin_token_hash' => hash('sha256', bin2hex(random_bytes(20))),
                'gateway_provider' => 'mock', 'gateway_credentials' => null, 'split_recipient_id' => null, 'status' => 'active',
            ]);
            $wsId = (int)$ws->id;
            $pdo->prepare('INSERT INTO custom_domains (workspace_id, domain, verification_token, is_primary) VALUES (?, ?, ?, 1)')
                ->execute([$wsId, $offer, bin2hex(random_bytes(16))]);
            // Campanha que a primeira ação da rifa liga sozinha (integration.activated / campaign.create / 1ª venda).
            $pdo->prepare("INSERT INTO campaigns (workspace_id, external_platform, external_campaign_id, title, ticket_price, status) VALUES (?, ?, 'camp_default', ?, 0, 'active')")
                ->execute([$wsId, $platform, 'Ação principal']);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        Billing::saveAccount($pdo, $wsId, [
            'commission_pct' => $pct,
            'collection_method' => in_array($in['collection_method'] ?? 'split', ['split', 'invoice'], true) ? $in['collection_method'] ?? 'split' : 'split',
            'billing_cycle' => (string)($in['billing_cycle'] ?? 'daily'),
            'sales_base' => 'pages',
            'plan_name' => rtrim(rtrim(number_format($pct, 2, ',', ''), '0'), ',') . '% das vendas das páginas',
            'contact_name' => (string)($in['contact_name'] ?? ''),
            'whatsapp' => preg_replace('/\D+/', '', (string)($in['contact_whatsapp'] ?? '')),
        ]);
        if ($partnerId > 0) Partners::link($pdo, $partnerId, $wsId, 100, date('Y-m-d'), $userId);
        try {
            $profiles = new \App\Crm\ClientProfileRepository($pdo);
            $profiles->ensureMany([$wsId]);
            $profiles->setStage($wsId, 'onboarding');
            $profiles->updateInfo($wsId, ['raffle_platform' => self::PLATFORMS[$platform], 'contact_name' => (string)($in['contact_name'] ?? ''), 'contact_whatsapp' => (string)($in['contact_whatsapp'] ?? '')]);
        } catch (\Throwable $e) {
            // a ficha do CRM é complementar
        }
        try {
            $pdo->prepare("INSERT INTO workspace_memberships (workspace_id, user_id, role) SELECT ?, user_id, 'super_admin' FROM workspace_memberships WHERE role = 'super_admin' AND workspace_id = (SELECT MIN(id) FROM workspaces WHERE type = 'super_admin') AND user_id NOT IN (SELECT user_id FROM workspace_memberships WHERE workspace_id = ?)")
                ->execute([$wsId, $wsId]);
        } catch (\Throwable $e) {}
        self::saveToken($pdo, $wsId, $token);
        return ['workspace_id' => $wsId, 'api_token' => $token, 'offer_domain' => $offer];
    }

    /** Token novo (o anterior segue valendo por 24 h, D-34). */
    public static function rotateToken(PDO $pdo, int $wsId): string
    {
        $token = bin2hex(random_bytes(20));
        (new \App\Repositories\WorkspaceRepository($pdo))->replaceApiTokenHash($wsId, hash('sha256', $token));
        self::saveToken($pdo, $wsId, $token);
        return $token;
    }

    /**
     * O kit precisa mostrar o token de novo (a plataforma pede por ele). Fica guardado cifrado com a
     * chave do app, só para o painel da equipe; o banco continua validando pelo hash.
     */
    private static function saveToken(PDO $pdo, int $wsId, string $token): void
    {
        try {
            $pdo->prepare('UPDATE workspaces SET api_token_sealed = ? WHERE id = ?')->execute([self::seal($token), $wsId]);
        } catch (\PDOException $e) {}
    }

    public static function token(PDO $pdo, int $wsId): ?string
    {
        try {
            $st = $pdo->prepare('SELECT api_token_sealed, api_token_hash FROM workspaces WHERE id = ?');
            $st->execute([$wsId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return null;
        }
        if (!$r || empty($r['api_token_sealed'])) return null;
        [$t, $primary] = self::open((string)$r['api_token_sealed']);
        if ($t === null || !hash_equals((string)$r['api_token_hash'], hash('sha256', $t))) return null;
        if (!$primary) self::saveToken($pdo, $wsId, $t); // lido com uma chave antiga: passa para a chave atual
        return $t;
    }

    /**
     * Recifra com a chave atual todos os tokens guardados com uma chave antiga (roda a cada start do container).
     * Preparação para desligar o SUPER_ADMIN_TOKEN (decisão do CTO, 13/12/2026): a chave dos tokens era a
     * primeira variável preenchida entre APP_KEY, POSTBACK_SECRET, SUPER_ADMIN_TOKEN e DB_PASSWORD; trocar ou
     * apagar uma delas deixava os tokens ilegíveis. Agora a leitura tenta todas e a gravação usa a primeira.
     * Ordem segura: 1) definir APP_KEY, 2) reiniciar (recifra tudo), 3) só então tirar o SUPER_ADMIN_TOKEN.
     * @return array{total:int, current:int, resealed:int, unreadable:int}
     */
    public static function resealAll(PDO $pdo): array
    {
        $out = ['total' => 0, 'current' => 0, 'resealed' => 0, 'unreadable' => 0];
        try {
            $rows = $pdo->query("SELECT id, api_token_sealed, api_token_hash FROM workspaces WHERE api_token_sealed IS NOT NULL AND api_token_sealed <> ''")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return $out;
        }
        foreach ($rows as $r) {
            $out['total']++;
            [$t, $primary] = self::open((string)$r['api_token_sealed']);
            if ($t === null || !hash_equals((string)$r['api_token_hash'], hash('sha256', $t))) { $out['unreadable']++; continue; }
            if ($primary) { $out['current']++; continue; }
            self::saveToken($pdo, (int)$r['id'], $t);
            $out['resealed']++;
        }
        return $out;
    }

    /** Variáveis que já serviram de chave, na ordem de preferência (a primeira preenchida cifra; todas leem). */
    private const KEY_SOURCES = ['APP_KEY', 'POSTBACK_SECRET', 'SUPER_ADMIN_TOKEN', 'DB_PASSWORD'];

    /** @return string[] chaves derivadas; [0] é a atual */
    private static function keys(): array
    {
        $E = '\App\Support\Env';
        $keys = [];
        foreach (self::KEY_SOURCES as $n) {
            $k = (string)(class_exists($E) ? $E::get($n, '') : (getenv($n) ?: ''));
            if ($k !== '') $keys[] = hash('sha256', 'onboarding-token|' . $k, true);
        }
        $keys[] = hash('sha256', 'onboarding-token|upscale-local', true);
        return array_values(array_unique($keys));
    }

    private static function seal(string $plain): string
    {
        $iv = random_bytes(12);
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::keys()[0], OPENSSL_RAW_DATA, $iv, $tag);
        return base64_encode($iv . $tag . $ct);
    }

    /** @return array{0:?string, 1:bool} texto e se foi lido com a chave atual (AES-GCM recusa chave errada) */
    private static function open(string $sealed): array
    {
        $b = base64_decode($sealed, true);
        if ($b === false || strlen($b) < 29) return [null, false];
        foreach (self::keys() as $i => $key) {
            $p = openssl_decrypt(substr($b, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16));
            if ($p !== false) return [$p, $i === 0];
        }
        return [null, false];
    }

    /** Mensagem pronta para a plataforma da rifa (WhatsApp): só o apontamento do domínio. */
    public static function message(array $k): string
    {
        $sub = explode('.', $k['offer_domain'])[0];
        $root = substr($k['offer_domain'], strlen($sub) + 1);
        return implode("\n", [
            'Olá! Preciso de um apontamento de domínio para o cliente *' . $k['name'] . '* (pós-venda upScale).',
            '',
            '*DNS de ' . $root . '*',
            'Tipo: CNAME',
            'Nome: ' . $sub,
            'Valor: ' . self::TARGET_HOST,
            '(se o provedor não aceitar CNAME: registro A ' . $sub . ' → ' . self::SERVER_IP . ')',
            'Na Cloudflare, deixar o proxy DESLIGADO (nuvem cinza, só DNS).',
            '',
            'Assim que fizerem, me avisem que eu confiro por aqui. Obrigado!',
        ]);
    }

    /** O que a equipe upScale configura no painel da rifa do cliente (não vai na mensagem). */
    public static function integration(array $k): array
    {
        $out = [
            ['label' => 'Token de API', 'value' => $k['api_token'] ?? null],
            ['label' => 'ID da campanha upScale (na ação que vai rodar)', 'value' => $k['campaign_id'] ? (string)$k['campaign_id'] : null],
        ];
        if (($k['platform'] ?? '') !== 'sorteamos') {
            $out[] = ['label' => 'Webhook de venda aprovada', 'value' => 'https://' . self::TARGET_HOST . '/api/v1/webhook'];
            $out[] = ['label' => 'Eventos da rifa', 'value' => 'https://' . self::TARGET_HOST . '/api/v1/raffle-events'];
        }
        return $out;
    }

    /** Situação de cada etapa da implantação, conferida agora. */
    public static function kit(PDO $pdo, int $wsId, bool $live = true): array
    {
        $st = $pdo->prepare("SELECT id, name, gateway_provider, gateway_credentials FROM workspaces WHERE id = ? AND type = 'merchant'");
        $st->execute([$wsId]);
        $w = $st->fetch(PDO::FETCH_ASSOC);
        if (!$w) throw new \InvalidArgumentException('Cliente não encontrado.');
        $st = $pdo->prepare('SELECT id, domain, status FROM custom_domains WHERE workspace_id = ? ORDER BY is_primary DESC, id DESC LIMIT 1');
        $st->execute([$wsId]);
        $dom = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        $offer = $dom ? (string)$dom['domain'] : '';
        $st = $pdo->prepare("SELECT id, title, external_campaign_id FROM campaigns WHERE workspace_id = ? ORDER BY (external_campaign_id <> 'camp_default') DESC, id ASC LIMIT 1");
        $st->execute([$wsId]);
        $camp = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        $acc = Billing::account($pdo, $wsId);
        $prof = [];
        try { $prof = (new \App\Crm\ClientProfileRepository($pdo))->get($wsId); } catch (\Throwable $e) {}
        $platformKey = array_search($prof['raffle_platform'] ?? '', self::PLATFORMS, true) ?: 'sorteamos';

        $steps = [];
        // 1. DNS
        $ips = $offer !== '' && $live ? (gethostbynamel($offer) ?: []) : [];
        $dnsOk = in_array(self::SERVER_IP, $ips, true);
        $steps[] = ['id' => 'dns', 'title' => 'Apontamento do domínio', 'who' => 'Plataforma da rifa',
            'ok' => $dnsOk, 'detail' => $dnsOk ? $offer . ' aponta para o servidor.' : ($ips ? $offer . ' aponta para ' . implode(', ', $ips) . ' (esperado ' . self::SERVER_IP . ').' : $offer . ' ainda não aponta para o servidor.')];
        // 2. HTTPS no EasyPanel
        $httpsOk = $dom && $dom['status'] === 'active';
        if (!$httpsOk && $dnsOk && $live) {
            $httpsOk = self::servesHttps($offer);
            if ($httpsOk) $pdo->prepare("UPDATE custom_domains SET status = 'active', last_checked_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([(int)$dom['id']]);
        }
        $steps[] = ['id' => 'https', 'title' => 'Domínio no EasyPanel (HTTPS)', 'who' => 'Equipe upScale',
            'ok' => $httpsOk, 'detail' => $httpsOk ? 'https://' . $offer . ' no ar com certificado.' : ($dnsOk ? 'Adicionar ' . $offer . ' no EasyPanel (Domínios do upscale-funnel, porta 80, HTTPS ligado).' : 'Depois do apontamento.')];
        // 3. Gateway
        $gwOk = ($w['gateway_provider'] ?? '') === 'fastsoft' && !empty($w['gateway_credentials']);
        $steps[] = ['id' => 'gateway', 'title' => 'Gateway de Pix do cliente', 'who' => 'Equipe upScale',
            'ok' => $gwOk, 'detail' => $gwOk ? 'FastSoft conectada.' : 'Conectar a chave da conta do cliente na ficha do cliente → Pix das ofertas.'];
        // 4. Integração na rifa
        $n = (int)self::scalar($pdo, 'SELECT COUNT(*) FROM order_access_tokens WHERE workspace_id = ?', [$wsId]);
        $ev = (int)self::scalar($pdo, 'SELECT COUNT(*) FROM raffle_sales WHERE workspace_id = ?', [$wsId]);
        $steps[] = ['id' => 'integration', 'title' => 'Integração configurada no painel da rifa', 'who' => 'Equipe upScale',
            'ok' => $n > 0, 'detail' => $n > 0 ? $n . ' venda(s) recebida(s)' . ($ev ? ' e ' . $ev . ' evento(s) da rifa.' : '.') : 'Configurar no painel da rifa do cliente (Integrações → UPSCALE) o token e o ID da campanha. Fica verde na 1ª venda recebida.'];
        // 5. Funil
        $flow = (int)self::scalar($pdo, 'SELECT COUNT(*) FROM offer_flows WHERE workspace_id = ? AND is_active = 1', [$wsId]);
        $pub = (int)self::scalar($pdo, "SELECT COUNT(*) FROM upsell_offers WHERE workspace_id = ? AND is_active = 1 AND is_published = 1", [$wsId]);
        $steps[] = ['id' => 'funnel', 'title' => 'Funil de ofertas publicado', 'who' => 'Equipe upScale',
            'ok' => $flow > 0 && $pub > 0, 'detail' => $flow > 0 && $pub > 0 ? $pub . ' oferta(s) publicada(s).' : 'Montar as ofertas e o funil em Funil (vídeos VTurb, preços e cotas).'];
        // 6. Primeira venda de oferta
        $paid = (int)self::scalar($pdo, "SELECT COUNT(*) FROM orders WHERE workspace_id = ? AND status = 'paid'", [$wsId]);
        $steps[] = ['id' => 'first_sale', 'title' => 'Primeira venda de oferta', 'who' => 'Comprador',
            'ok' => $paid > 0, 'detail' => $paid > 0 ? $paid . ' venda(s) paga(s) nas páginas.' : 'Aparece aqui quando o primeiro Pix de oferta for pago.'];

        $partner = null;
        try {
            $st = $pdo->prepare("SELECT w.name, (SELECT r.pct FROM partner_rules r WHERE r.partner_id = l.partner_id AND (r.workspace_id IS NULL OR r.workspace_id = l.workspace_id) AND r.valid_to IS NULL ORDER BY (r.workspace_id IS NULL) ASC, r.valid_from DESC LIMIT 1) AS pct FROM partner_clients l JOIN workspaces w ON w.id = l.partner_id WHERE l.workspace_id = ? AND l.active = 1 LIMIT 1");
            $st->execute([$wsId]);
            $partner = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (\Throwable $e) {}

        $token = self::token($pdo, $wsId);
        $k = [
            'workspace_id' => $wsId, 'name' => (string)$w['name'], 'platform' => $platformKey, 'platform_label' => self::PLATFORMS[$platformKey],
            'offer_domain' => $offer, 'campaign_id' => $camp ? (int)$camp['id'] : null, 'campaign_title' => $camp['title'] ?? null,
            'api_token' => $token, 'token_available' => $token !== null,
            'previous_token_until' => (new \App\Repositories\WorkspaceRepository($pdo))->previousApiTokenUntil($wsId),
            'plan' => ['pct' => (float)($acc['commission_pct'] ?? 0), 'collection_method' => $acc['collection_method'] ?? 'invoice', 'cycle' => $acc['billing_cycle'] ?? ''],
            'partner' => $partner,
            'steps' => $steps, 'done' => count(array_filter($steps, fn($s) => $s['ok'])), 'total' => count($steps),
        ];
        $k['message'] = self::message($k);
        $k['integration'] = self::integration($k);
        return $k;
    }

    private static function servesHttps(string $host): bool
    {
        if (!function_exists('curl_init')) return false;
        $ch = curl_init('https://' . $host . '/api/v1/raffle-events');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_SSL_VERIFYPEER => true]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code === 200 && is_string($body) && str_contains($body, '"ok"');
    }

    private static function scalar(PDO $pdo, string $sql, array $args): mixed
    {
        try {
            $st = $pdo->prepare($sql);
            $st->execute($args);
            return $st->fetchColumn();
        } catch (\PDOException $e) {
            return 0;
        }
    }
}
