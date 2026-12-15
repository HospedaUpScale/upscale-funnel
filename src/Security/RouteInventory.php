<?php
declare(strict_types=1);

namespace App\Security;

/**
 * Inventário de autenticação das rotas, lido do código (sem executar nada).
 * Heurística: procura no arquivo os mecanismos de autenticação e de escopo usados no projeto.
 * Serve para revisão humana; o teste RouteInventoryTest usa só a regra "rota do admin precisa
 * autenticar", que não depende de interpretação.
 */
final class RouteInventory
{
    /** Rotas do admin que são públicas de propósito (entrar, sair, recuperar senha). */
    public const ADMIN_PUBLIC = ['api/admin/login.php', 'api/admin/logout.php', 'api/admin/password.php', 'api/admin/auth-status.php'];

    /**
     * Rotas do painel que não recebem um cliente qualquer: o papel decide tudo no próprio código, conferido
     * na revisão do plano 2.2 (15/12/2026). Mudou a rota? Confira de novo antes de manter aqui.
     */
    public const ROLE_ONLY = [
        'api/admin/audit-log.php'       => 'só o dono da conta',
        'api/admin/billing.php'         => 'só o master',
        'api/admin/super-dashboard.php' => 'só o master',
        'api/admin/v2/manutencao.php'   => 'só o master',
        'api/admin/sale-push.php'       => 'só a inscrição do próprio usuário',
        'api/admin/users.php'           => 'cliente recusado; parceiro só nas subcontas',
        'api/admin/workspaces.php'      => 'cliente só o próprio; parceiro só as subcontas',
        'api/admin/partner-metrics.php' => 'cliente recusado; parceiro só o próprio',
    ];

    /** @return array<int,array<string,mixed>> */
    public static function scan(string $root): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/api', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && $f->getExtension() === 'php') $files[] = $f->getPathname();
        }
        foreach (glob($root . '/*.php') ?: [] as $f) $files[] = $f;
        $rows = [];
        foreach ($files as $path) {
            $rel = str_replace('\\', '/', substr($path, strlen($root) + 1));
            if (preg_match('#^api/(bootstrap|config)\.php$|^api/logs/#', $rel)) continue;
            $code = (string)file_get_contents($path);
            // Rota que só inclui outra (ex.: api/webhook/pix.php → api/webhook.php): herda o código dela.
            if (preg_match_all('#require(?:_once)?\s+__DIR__\s*\.\s*\'(/[^\']+\.php)\'#', $code, $inc)) {
                foreach ($inc[1] as $i) {
                    $target = realpath(dirname($path) . $i);
                    if ($target && !preg_match('#(bootstrap|autoload|config)\.php$#', $target) && str_starts_with($target, $root . DIRECTORY_SEPARATOR . 'api')) {
                        $code .= "\n" . (string)file_get_contents($target);
                    }
                }
            }
            $rows[] = self::analyze($rel, $code);
        }
        usort($rows, fn($a, $b) => strcmp($a['route'], $b['route']));
        return $rows;
    }

    /** @return array<string,mixed> */
    public static function analyze(string $route, string $code): array
    {
        $auth = [];
        if (preg_match('/(Access|\$accessClass)::(requireAuth|auth)\s*\(/', $code)) $auth[] = 'login do painel (Access)';
        if (preg_match('/->authenticate\s*\(/', $code)) $auth[] = 'token admin (AdminAuth)';
        if (preg_match('/WebhookAuth::|findByApiToken|X-Api-Token|api_token_hash/', $code)) $auth[] = 'token de API do cliente';
        if (preg_match('/order_access_tokens|\$cardToken|card_token/', $code)) $auth[] = 'token do card do comprador';
        if (preg_match('/postbackKey|hash_equals\s*\(\s*GatewayFactory/', $code)) $auth[] = 'chave do aviso do gateway';
        if (preg_match('/X-Upscale-Signature|X-Webhook-Signature|X-Hub-Signature|hash_hmac\s*\(.+HTTP_X_/', $code)) $auth[] = 'assinatura HMAC';

        $perms = [];
        if (preg_match_all('/Access::(?:can|require)\s*\(\s*\$\w+\s*,\s*[\'"]([a-z_.]+)[\'"]/', $code, $m)) $perms = array_values(array_unique($m[1]));
        // Guard único (plano 2.2): Guard::workspace($pdo, $auth, $ws, 'perm') confere escopo e permissão pela matriz.
        if (preg_match_all('/Guard::workspace\s*\([^;]*?,\s*[\'"]([a-z_.]+)[\'"]\s*\)/', $code, $m)) $perms = array_values(array_unique(array_merge($perms, $m[1])));
        $roleCheck = (bool)preg_match('/role\'\]\s*(\?\?\s*\'[^\']*\'\s*\)\s*)?[!=]==\s*\'(super_admin|partner_admin|merchant_admin)\'|in_array\(\s*\$auth\[\'role\'\]/', $code);
        $scope = (bool)preg_match('/Access::(requireWorkspace|visibleWorkspaceIds|scopeSql|canSeeWorkspace)|Guard::workspace|Acesso negado para (est|a )|workspace->id\s*!==|canManage/', $code);
        // Sem login quando APP_ENV=local: "!$auth && (app_env) !== 'local'", "!$auth && !$isLocal" ou o if aninhado.
        $localBypass = (bool)preg_match('/!\$auth\s*&&\s*(!\$isLocal|\(\$config\[\'app_env\'\][^)]*\)\s*!==\s*\'local\')|if\s*\(!\$auth\)\s*\{?\s*if\s*\(\(\$config\[\'app_env\'\][^)]*\)\s*!==\s*\'local\'\)/', $code);
        $writes = (bool)preg_match('/method\(\)\s*[!=]==\s*\'(POST|PUT|DELETE|PATCH)\'|REQUEST_METHOD\'\]\s*[!=]==\s*\'(POST|PUT|DELETE|PATCH)\'|\$_POST|php:\/\/input|->all\(\)/', $code);

        $isAdmin = str_starts_with($route, 'api/admin/');
        $risk = 'ok';
        if (!$auth) {
            if ($isAdmin && !in_array($route, self::ADMIN_PUBLIC, true)) $risk = 'sem_auth_admin';
            else $risk = 'publica';
        } elseif ($isAdmin && !$perms && in_array('token admin (AdminAuth)', $auth, true) && !in_array('login do painel (Access)', $auth, true)) {
            $risk = in_array($route, self::ADMIN_PUBLIC, true) ? 'ok' : (isset(self::ROLE_ONLY[$route]) ? 'papel' : 'so_adminauth');
        }

        return [
            'route' => $route, 'auth' => $auth, 'perms' => $perms, 'role_check' => $roleCheck,
            'scope' => $scope, 'local_bypass' => $localBypass, 'writes' => $writes, 'risk' => $risk,
        ];
    }

    public static function markdown(array $rows): string
    {
        $labels = [
            'ok' => 'ok',
            'publica' => 'pública (conferir se é de propósito)',
            'papel' => 'ok: papel conferido no código',
            'so_adminauth' => 'só AdminAuth: sem a matriz de permissões do Access',
            'sem_auth_admin' => '**SEM AUTENTICAÇÃO**',
        ];
        $count = array_count_values(array_column($rows, 'risk'));
        $md = "# Inventário de autenticação das rotas\n\n"
            . "Gerado por `php scripts/routes-inventory.php` a partir do código (heurística, sem executar nada). "
            . "Serve de base para a tarefa 2.2 do plano (um único guard por rota). Regere depois de mudar rotas.\n\n"
            . "Resumo: " . count($rows) . " rotas · "
            . ($count['ok'] ?? 0) . " ok · "
            . ($count['papel'] ?? 0) . " com papel conferido no código · "
            . ($count['so_adminauth'] ?? 0) . " só AdminAuth · "
            . ($count['publica'] ?? 0) . " públicas · "
            . ($count['sem_auth_admin'] ?? 0) . " do admin sem autenticação.\n\n"
            . "Colunas: **Autenticação** = como a rota reconhece quem chama · **Permissão** = permissões do `Access` conferidas "
            . "(papel = compara o papel direto no código) · **Escopo** = limita ao cliente de quem chama · "
            . "**Local** = sem login quando `APP_ENV=local` · **Escreve** = aceita POST/corpo.\n\n";
        $local = count(array_filter($rows, fn($r) => $r['local_bypass']));
        $md .= "## Observações da revisão (12/12/2026)\n\n"
            . "1. `api/pix-status.php` era pública pelo número sequencial da transação. **Corrigido**: os detalhes (cotas, números, "
            . "horário) só saem com a chave devolvida pelo `pix-upsell` ou com o token do card ligado ao pedido; sem eles, só "
            . "pago/pendente/vencido, com limite de 40 consultas por minuto por IP.
"
            . "2. Tarefa 2.2 (15/12/2026): as rotas que recebem um cliente usam o guard único `Guard::workspace` (escopo + "
            . "permissão pela matriz do `Access`), com teste de acesso cruzado entre dois clientes. As marcadas \"papel conferido "
            . "no código\" não recebem um cliente qualquer (lista `ROLE_ONLY`). As rotas antigas seguem sem aceitar Gestor de "
            . "contas e Operador.\n"
            . "3. $local rotas dispensam login quando `APP_ENV=local`. Produção nunca pode subir com `APP_ENV=local`.\n"
            . "4. CORS: `api/admin/*` só aceita o próprio domínio e não abre em iframe (**corrigido**). As rotas do comprador e "
            . "das integrações usam lista de origens (`src/Security/Cors.php`): o próprio domínio, o domínio base, os domínios "
            . "dos clientes e `CORS_EXTRA_ORIGINS`. Em `CORS_MODE=report` (padrão) ainda liberam para todos e registram origens "
            . "desconhecidas na Central de erros; `CORS_MODE=enforce` fecha para a lista.\n"
            . "5. `api/v1/offer.php` aceita `workspace_id` na URL e devolve a oferta ativa de qualquer cliente (dado público da oferta; risco baixo).\n\n"
            . "## Rotas\n\n"
            . "| Rota | Autenticação | Permissão | Escopo | Local | Escreve | Situação |\n|---|---|---|---|---|---|---|\n";
        foreach ($rows as $r) {
            $perm = $r['perms'] ? '`' . implode('`, `', $r['perms']) . '`' : ($r['role_check'] ? 'papel' : '—');
            $md .= '| `' . $r['route'] . '` | ' . ($r['auth'] ? implode(', ', $r['auth']) : 'nenhuma') . ' | ' . $perm . ' | '
                . ($r['scope'] ? 'sim' : '—') . ' | ' . ($r['local_bypass'] ? 'sim' : '—') . ' | ' . ($r['writes'] ? 'sim' : '—') . ' | '
                . ($r['risk'] === 'papel' ? 'ok: papel conferido no código (' . self::ROLE_ONLY[$r['route']] . ')' : $labels[$r['risk']]) . " |\n";
        }
        return $md;
    }
}
