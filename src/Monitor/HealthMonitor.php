<?php

declare(strict_types=1);

namespace App\Monitor;

use App\Campaigns\OfferFlow;
use App\Pix\FastSoftGateway;
use App\Pix\GatewayFactory;
use App\Repositories\WorkspaceRepository;
use App\Support\PrivateAccess;
use App\Support\PublicUrl;
use PDO;

/**
 * Monitor de saúde (Saúde no painel). Confere sozinho, a cada 2 minutos, se a venda pós-compra
 * de cada cliente com funil ativo está funcionando de ponta a ponta:
 *
 *   funil publicado · cada página abre com preço/cotas/vídeo · vídeo da VTurb carrega · domínio com HTTPS
 *   · conexão com o gateway de Pix · último Pix real gerado para comprador (sem criar cobrança)
 *   · Pix das ofertas sem erro · cotas pagas entregues à rifa · endereço de retorno nas vendas.
 *
 * Grava o último resultado de cada conferência (health_checks) e abre/fecha alertas (tabela alerts,
 * regra "saude") quando algo quebra ou volta. Nada aqui muda venda, pedido ou cliente.
 */
final class HealthMonitor
{
    public const RULE = 'saude';
    /** Sem Pix real de comprador nesse período, a Saúde avisa (aviso, não falha). */
    public const PIX_RECENT_HOURS = 24;

    /** @var callable(string,string,array,int):array{0:int,1:string,2:string} */
    private $http;
    private array $results = [];

    public function __construct(private PDO $pdo, private array $config, ?callable $http = null)
    {
        $this->http = $http ?? [self::class, 'curl'];
    }

    /** Clientes com funil ativo (os que vendem oferta agora). @return int[] */
    public function activeWorkspaces(): array
    {
        try {
            $ids = $this->pdo->query("SELECT DISTINCT f.workspace_id FROM offer_flows f JOIN workspaces w ON w.id = f.workspace_id
                WHERE f.is_active = 1 AND (w.status IS NULL OR w.status = 'active')")->fetchAll(PDO::FETCH_COLUMN);
        } catch (\PDOException $e) {
            return [];
        }
        return array_map('intval', $ids);
    }

    /** Roda todas as conferências de um cliente. @return list<array{key:string,label:string,status:string,message:string,detail:array}> */
    public function runWorkspace(int $wsId, bool $forcePixCharge = false): array
    {
        $this->results = [];
        $t0 = microtime(true);
        $ws = (new WorkspaceRepository($this->pdo))->findById($wsId);
        if (!$ws) return [];
        $base = PublicUrl::base($this->pdo, $wsId);
        $host = (string)parse_url($base, PHP_URL_HOST);

        // 1. Funil e páginas de cada campanha com funil ativo
        $st = $this->pdo->prepare('SELECT campaign_id FROM offer_flows WHERE workspace_id = ? AND is_active = 1');
        $st->execute([$wsId]);
        $offersSeen = [];
        foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $campaignId) {
            $flow = OfferFlow::load($this->pdo, $wsId, $campaignId);
            $servable = OfferFlow::servableIds($this->pdo, $wsId, $campaignId);
            $ids = [];
            foreach ($flow['steps'] ?? [] as $s) foreach ([$s['upsell'], $s['downsell']] as $id) if ($id) $ids[] = (int)$id;
            $missing = array_values(array_diff($ids, $servable));
            if (!$flow || !$flow['steps']) {
                $this->add("funil_$campaignId", 'Funil da campanha ' . $campaignId, 'fail', 'Funil ativo sem nenhum passo: o comprador não vê oferta.');
            } elseif ($missing) {
                $this->add("funil_$campaignId", 'Funil da campanha ' . $campaignId, 'fail', 'Oferta do funil despublicada ou desativada: ' . implode(', ', $missing) . '. Esse passo é pulado.');
            } else {
                $mode = OfferFlow::perPurchase($flow) ? 'um passo por compra' : 'passos em sequência';
                $this->add("funil_$campaignId", 'Funil da campanha ' . $campaignId, 'ok', count($flow['steps']) . ' passo(s) publicado(s), ' . $mode . '.');
            }
            foreach (array_diff($ids, $missing) as $offerId) {
                if (isset($offersSeen[$offerId])) continue;
                $offersSeen[$offerId] = true;
                $this->checkOffer($wsId, $offerId, $host);
            }
        }

        // 2. Domínio do cliente com HTTPS
        if ($host !== '' && !PrivateAccess::isSystemHost($host, $this->config)) {
            [$code, , $err] = ($this->http)('GET', 'https://' . $host . '/o/obrigado', [], 8);
            $okDomain = $code >= 200 && $code < 400;
            $this->add('dominio', 'Domínio ' . $host, $okDomain ? 'ok' : 'fail',
                $okDomain ? 'Responde com HTTPS.' : 'Não abriu (' . ($code ?: $err) . '). Confira o DNS e o certificado no EasyPanel.');
        }

        // 3. Pix
        $this->checkPix($wsId, $ws, $forcePixCharge);

        // 4. Entrega das cotas à rifa e endereço de retorno nas vendas
        $this->checkDelivery($wsId);

        $this->save($wsId, (int)round((microtime(true) - $t0) * 1000));
        return $this->results;
    }

    private function checkOffer(int $wsId, int $offerId, string $host): void
    {
        $st = $this->pdo->prepare('SELECT id, title, slug, price, quota_count, vturb_player_id, theme_config FROM upsell_offers WHERE id = ? AND workspace_id = ?');
        $st->execute([$offerId, $wsId]);
        $o = $st->fetch(PDO::FETCH_ASSOC);
        if (!$o) return;
        $label = 'Página: ' . $o['title'];
        $path = '/o/' . $o['slug'];
        $url = PrivateAccess::previewUrl($this->config, 'http://127.0.0.1' . $path);
        [$code, $body, $err] = ($this->http)('GET', $url, ['Host: ' . ($host ?: 'upscalefunnel.site'), 'X-Forwarded-Proto: https'], 8);
        $data = null;
        if (preg_match('/__INITIAL_OFFER_DATA__ = (\{.*?\});<\/script>/s', $body, $m)) $data = json_decode($m[1], true);
        if ($code !== 200 || !is_array($data)) {
            $this->add("pagina_$offerId", $label, 'fail', 'A página não abriu (' . ($code ?: $err) . ').', ['url' => $path]);
            return;
        }
        $price = (float)($data['price'] ?? 0);
        $quotas = (int)($data['quota_count'] ?? 0);
        $problems = [];
        if ($price <= 0) $problems[] = 'sem preço';
        if ($quotas <= 0) $problems[] = 'sem cotas';
        $theme = is_array($data['theme'] ?? null) ? $data['theme'] : [];
        $anchor = (float)($theme['anchor_price'] ?? 0);
        if ($anchor > 0 && $anchor <= $price) $problems[] = 'preço "de" menor que o preço';
        $script = (string)($theme['vturb_script_url'] ?? '');
        $video = (string)($theme['video_src'] ?? '');
        if ($script === '' && $video === '') $problems[] = 'sem vídeo';
        $this->add("pagina_$offerId", $label, $problems ? 'warn' : 'ok',
            $problems ? 'Abre, mas: ' . implode(', ', $problems) . '.' : sprintf('Abre: R$ %s, %d cotas.', number_format($price, 2, ',', '.'), $quotas),
            ['url' => $path, 'price' => $price, 'quotas' => $quotas]);

        if ($script !== '') {
            [$vc, , $verr] = ($this->http)('GET', $script, [], 8);
            $this->add("video_$offerId", 'Vídeo: ' . $o['title'], $vc === 200 ? 'ok' : 'fail',
                $vc === 200 ? 'Player da VTurb carrega.' : 'Player da VTurb não carregou (' . ($vc ?: $verr) . '). A página fica sem vídeo.');
        }
    }

    private function checkPix(int $wsId, $ws, bool $force): void
    {
        $creds = is_array($ws->gatewayCredentials) ? $ws->gatewayCredentials : [];
        $provider = strtolower((string)$ws->gatewayProvider);
        $testOn = \App\Support\PixTestMode::active($this->pdo, $wsId);
        if ($provider !== FastSoftGateway::PROVIDER || empty($creds['secret_key'])) {
            $this->add('pix_gateway', 'Pix: gateway', 'fail', 'Sem gateway conectado: as ofertas geram Pix simulado, sem cobrança real.');
            return;
        }
        if ($testOn) $this->add('pix_modo_teste', 'Pix: modo de teste', 'warn', 'Pix de teste ligado: as ofertas não cobram de verdade.');
        else $this->add('pix_modo_teste', 'Pix: modo de teste', 'ok', 'Desligado: as ofertas cobram de verdade.');

        $gw = new FastSoftGateway($creds, ['expiry_minutes' => 30, 'postback_url' => GatewayFactory::postbackUrl($this->config, $wsId, (string)$creds['secret_key'])]);
        try {
            $p = $gw->probe();
            $this->add('pix_gateway', 'Pix: conexão com a FastSoft', $p['ok'] ? 'ok' : 'fail',
                $p['ok'] ? 'Chave aceita.' : 'A FastSoft recusou a chave (HTTP ' . $p['code'] . ')' . ($p['message'] ? ': ' . $p['message'] : '.'));
        } catch (\Throwable $e) {
            $this->add('pix_gateway', 'Pix: conexão com a FastSoft', 'fail', 'Sem resposta da FastSoft: ' . mb_substr($e->getMessage(), 0, 160));
        }

        // A rodada automática NÃO cria cobrança: antes saía um Pix real de R$ 1 por hora, por cliente,
        // que ficava aberto na FastSoft sem pedido. A conexão já é provada pela chave aceita acima;
        // aqui só olha quando saiu o último Pix real para um comprador. A cobrança de R$ 1 só sai
        // quando alguém pede na tela Saúde (botão) ou roda "php scripts/monitor.php <ws> --pix".
        if ($force) {
            try {
                $gw->createCharge($ws, 0, 1.00, 'Conferência manual upScale (não pagar)', null, 'Monitor upScale');
                $this->add('pix_cobranca', 'Pix: cobrança real', 'ok', 'Cobrança de teste pedida manualmente e gerada às ' . gmdate('H:i', time() - 3 * 3600) . ' (R$ 1, sem pedido).');
            } catch (\Throwable $e) {
                $this->add('pix_cobranca', 'Pix: cobrança real', 'fail', 'A cobrança não saiu: ' . mb_substr($e->getMessage(), 0, 180));
            }
        } else {
            $lastAt = null;
            try {
                $st = $this->pdo->prepare("SELECT MAX(t.created_at) FROM transactions t JOIN orders o ON o.id = t.order_id
                                            WHERE o.workspace_id = ? AND t.gateway = ?");
                $st->execute([$wsId, FastSoftGateway::PROVIDER]);
                $lastAt = $st->fetchColumn() ?: null;
                $st->closeCursor();
            } catch (\PDOException $e) {}
            $ts = $lastAt ? (strtotime($lastAt . ' UTC') ?: 0) : 0;
            if ($ts && time() - $ts <= self::PIX_RECENT_HOURS * 3600) {
                $this->add('pix_cobranca', 'Pix: cobrança real', 'ok', 'Último Pix real gerado para comprador às ' . gmdate('d/m H:i', $ts - 3 * 3600) . '.');
            } else {
                $this->add('pix_cobranca', 'Pix: cobrança real', 'warn', 'Nenhum Pix real gerado para comprador nas últimas ' . self::PIX_RECENT_HOURS
                    . ' horas. Para conferir agora, gere um Pix de teste de R$ 1 na tela Saúde.');
            }
        }

        // Pix das ofertas que falharam para compradores na última hora.
        $fails = 0;
        try {
            $since = gmdate('Y-m-d H:i:s', time() - 3600);
            $st = $this->pdo->prepare("SELECT COUNT(*) FROM error_events WHERE workspace_id = ? AND kind = 'pix_error' AND created_at >= ?");
            $st->execute([$wsId, $since]);
            $fails = (int)$st->fetchColumn();
        } catch (\PDOException $e) {}
        $review = \App\Support\PaymentReview::openCount($this->pdo, $wsId);
        $this->add('pix_analise', 'Pagamentos em análise', $review ? 'fail' : 'ok',
            $review ? $review . ' pagamento(s) com valor menor que o cobrado, sem cotas liberadas. Veja a Central de erros.' : 'Nenhum pagamento em análise.');
        $this->add('pix_compradores', 'Pix das ofertas (última hora)', $fails ? 'fail' : 'ok',
            $fails ? $fails . ' Pix de comprador falharam na última hora. Veja a Central de erros.' : 'Nenhuma falha ao gerar Pix para compradores.');
    }

    private function checkDelivery(int $wsId): void
    {
        $since = gmdate('Y-m-d H:i:s', time() - 24 * 3600);
        // Pagos sem aviso entregue à rifa (as cotas podem não ter entrado na compra).
        $notDelivered = 0; $paid = 0;
        try {
            $st = $this->pdo->prepare("SELECT reservation FROM orders WHERE workspace_id = ? AND status = 'paid' AND paid_at >= ?");
            $st->execute([$wsId, $since]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $r) {
                $paid++;
                $res = json_decode((string)$r, true);
                if (!is_array($res) || empty($res['raffle_notified'])) $notDelivered++;
            }
        } catch (\PDOException $e) {}
        $this->add('cotas_entregues', 'Cotas pagas entregues à rifa (24 h)', $notDelivered ? 'fail' : 'ok',
            $notDelivered ? "$notDelivered de $paid oferta(s) paga(s) sem confirmação da rifa: as cotas podem não ter entrado. Confira e reenvie."
                : ($paid ? "$paid oferta(s) paga(s), todas confirmadas pela rifa." : 'Nenhuma oferta paga nas últimas 24 h.'));

        // Vendas recentes sem endereço de retorno: o aviso cai no endereço do painel.
        $total = 0; $noCallback = 0; $noBack = 0;
        try {
            $st = $this->pdo->prepare('SELECT callback_url, back_url FROM order_access_tokens WHERE workspace_id = ? AND created_at >= ? ORDER BY id DESC LIMIT 50');
            $st->execute([$wsId, $since]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $total++;
                if (trim((string)$r['callback_url']) === '') $noCallback++;
                if (trim((string)$r['back_url']) === '') $noBack++;
            }
        } catch (\PDOException $e) {}
        $fallback = '';
        try {
            $st = $this->pdo->prepare('SELECT postback_url FROM workspaces WHERE id = ?');
            $st->execute([$wsId]);
            $fallback = trim((string)$st->fetchColumn());
        } catch (\PDOException $e) {}
        $fallbackOk = $fallback !== '' && str_starts_with($fallback, 'https://') && !preg_match('/ngrok|localhost|127\.0\.0\.1/i', $fallback);
        if (!$total) {
            $this->add('retorno_vendas', 'Endereço de retorno nas vendas', 'ok', 'Nenhuma venda da rifa nas últimas 24 h.');
        } elseif ($noCallback && !$fallbackOk && ($noCallback / $total) > 0.2) {
            $this->add('retorno_vendas', 'Endereço de retorno nas vendas', 'fail',
                "$noCallback de $total venda(s) chegaram sem callback_url e o endereço do painel não serve ($fallback). Quem pagar a oferta pode ficar sem as cotas.");
        } elseif ($noCallback) {
            // Poucas vendas sem retorno (ex.: testes manuais) é atenção; acima de 20% vira problema.
            $this->add('retorno_vendas', 'Endereço de retorno nas vendas', 'warn', "$noCallback de $total venda(s) sem callback_url: o aviso dessas vai para o endereço do painel" . ($fallbackOk ? '.' : ', que não serve. Confira se são vendas de teste.'));
        } else {
            $this->add('retorno_vendas', 'Endereço de retorno nas vendas', 'ok', "As $total últimas vendas trouxeram o endereço de retorno.");
        }
        if ($total) {
            $this->add('volta_site', 'Volta para o site da rifa', $noBack ? 'warn' : 'ok',
                $noBack ? "$noBack de $total venda(s) sem back_url: o comprador fica na tela de confirmação." : 'Todas as vendas trouxeram a página do pedido (back_url).');
        }
    }

    private function add(string $key, string $label, string $status, string $message, array $detail = []): void
    {
        $this->results[] = ['key' => $key, 'label' => $label, 'status' => $status, 'message' => $message, 'detail' => $detail];
    }

    private function lastCheck(int $wsId, string $key): ?array
    {
        try {
            $st = $this->pdo->prepare('SELECT * FROM health_checks WHERE workspace_id = ? AND check_key = ?');
            $st->execute([$wsId, $key]);
            return $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (\PDOException $e) {
            return null;
        }
    }

    /** Grava o resultado, tira conferências que sumiram (oferta saiu do funil) e abre/fecha alertas. */
    private function save(int $wsId, int $ms): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $counts = ['ok' => 0, 'warn' => 0, 'fail' => 0];
        $keys = [];
        foreach ($this->results as $r) {
            $counts[$r['status']] = ($counts[$r['status']] ?? 0) + 1;
            $keys[] = $r['key'];
            $prev = $this->lastCheck($wsId, $r['key']);
            $since = ($prev && $prev['status'] === $r['status']) ? ($prev['since_at'] ?: $now) : $now;
            $fails = $r['status'] === 'fail' ? (int)($prev['fail_count'] ?? 0) + 1 : 0;
            $checkedAt = !empty($r['keep_time']) && $prev ? (string)$prev['checked_at'] : $now;
            $detail = json_encode($r['detail'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($prev) {
                $this->pdo->prepare('UPDATE health_checks SET label = ?, status = ?, message = ?, detail = ?, fail_count = ?, since_at = ?, checked_at = ? WHERE id = ?')
                    ->execute([$r['label'], $r['status'], mb_substr($r['message'], 0, 500), $detail, $fails, $since, $checkedAt, (int)$prev['id']]);
            } else {
                $this->pdo->prepare('INSERT INTO health_checks (workspace_id, check_key, label, status, message, detail, fail_count, since_at, checked_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$wsId, $r['key'], $r['label'], $r['status'], mb_substr($r['message'], 0, 500), $detail, $fails, $since, $checkedAt]);
            }
            $this->syncAlert($wsId, $r, $now);
        }
        if ($keys) {
            $in = implode(',', array_fill(0, count($keys), '?'));
            $this->pdo->prepare("DELETE FROM health_checks WHERE workspace_id = ? AND check_key NOT IN ($in)")->execute(array_merge([$wsId], $keys));
        }
        $this->pdo->prepare('INSERT INTO health_runs (workspace_id, ok_count, warn_count, fail_count, ms, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$wsId, $counts['ok'], $counts['warn'], $counts['fail'], $ms, $now]);
        // Guarda só as últimas 24 h de rodadas.
        $this->pdo->prepare('DELETE FROM health_runs WHERE workspace_id = ? AND created_at < ?')->execute([$wsId, gmdate('Y-m-d H:i:s', time() - 86400)]);
    }

    /** Falha abre (ou mantém) um alerta crítico; voltou ao normal, o alerta é resolvido sozinho. */
    private function syncAlert(int $wsId, array $r, string $now): void
    {
        try {
            $dk = self::RULE . ':' . $wsId . ':' . $r['key'];
            $st = $this->pdo->prepare("SELECT id FROM alerts WHERE dedupe_key = ? AND status <> 'resolvido' ORDER BY id DESC LIMIT 1");
            $st->execute([$dk]);
            $id = $st->fetchColumn();
            if ($r['status'] === 'fail') {
                $title = mb_substr('Saúde: ' . $r['label'], 0, 255);
                if ($id) {
                    $this->pdo->prepare('UPDATE alerts SET title = ?, detail = ?, last_seen_at = ?, occurrences = occurrences + 1 WHERE id = ?')
                        ->execute([$title, mb_substr($r['message'], 0, 1000), $now, $id]);
                } else {
                    $this->pdo->prepare("INSERT INTO alerts (rule_key, workspace_id, title, detail, severity, status, dedupe_key, action_label, action_url, occurrences, first_seen_at, last_seen_at, created_at)
                        VALUES (?, ?, ?, ?, 'critico', 'aberto', ?, 'Ver Saúde', ?, 1, ?, ?, ?)")
                        ->execute([self::RULE, $wsId, $title, mb_substr($r['message'], 0, 1000), $dk, '/hub/v2/saude.html?ws=' . $wsId, $now, $now, $now]);
                }
            } elseif ($id) {
                $this->pdo->prepare("UPDATE alerts SET status = 'resolvido', resolved_by = 'monitor', resolved_at = ? WHERE id = ?")->execute([$now, $id]);
            }
        } catch (\PDOException $e) {
            // tabela de alertas ausente: o monitor segue funcionando
        }
    }

    /** @return array{0:int,1:string,2:string} [código HTTP, corpo, erro] */
    public static function curl(string $method, string $url, array $headers = [], int $timeout = 8): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'upScale-Monitor/1.0', CURLOPT_MAXFILESIZE => 2_000_000,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return [$code, is_string($body) ? $body : '', $err];
    }
}
