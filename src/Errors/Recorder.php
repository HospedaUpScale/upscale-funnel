<?php

namespace App\Errors;

use PDO;

/**
 * Central de erros: grava erros (da página do comprador e do servidor) agrupados por assinatura,
 * e os passos da jornada de quem teve erro ("o caminho de uma pessoa").
 *
 * Regras:
 *  - Assinatura = tipo + mensagem normalizada (sem números, ids, URLs com parâmetros) + passo do funil.
 *    Mesmo erro em clientes diferentes vira um grupo por cliente (UNIQUE workspace_id + assinatura).
 *  - Telefone, CPF e e-mail são mascarados ANTES de gravar (mensagem e detalhe técnico).
 *  - Gravar erro nunca pode quebrar quem chamou: os métodos públicos de registro engolem exceções.
 *  - Grupo resolvido que volta a acontecer reabre como "novo"; ignorado continua ignorado.
 *  - Horários gravados em UTC (Y-m-d H:i:s).
 */
class Recorder
{
    public const SEVERITIES = ['critical', 'high', 'medium', 'low'];
    public const STATUSES = ['novo', 'investigando', 'resolvido', 'ignorado'];
    public const STEPS = ['pagina', 'raspadinha', 'oferta', 'checkout', 'pix', 'pagamento', 'webhook', 'rifa', 'live', ''];
    /** Passos da jornada aceitos do navegador (não viram grupo de erro). */
    public const JOURNEY = ['view', 'reveal', 'cta_click', 'pix_ok', 'pix_error', 'pix_open', 'paid', 'decline', 'video_play', 'leave'];

    /**
     * Tipos de erro conhecidos: título simples, gravidade, passo padrão e explicação para quem não é técnico.
     * @var array<string, array{0:string,1:string,2:string,3:string}>
     */
    public const CATALOG = [
        'pix_timeout'     => ['O comprador clica em Gerar Pix e o Pix não aparece', 'critical', 'checkout',
            'A pessoa tocou no botão de comprar, a página ficou esperando e a janela do Pix não abriu. Ela desiste sem conseguir pagar. Costuma ser servidor lento, internet fraca do comprador ou erro na geração do Pix.'],
        'pix_error'       => ['O Pix volta com erro para o comprador', 'critical', 'checkout',
            'A pessoa tocou em comprar e recebeu a mensagem "Não foi possível gerar a chave Pix". A venda se perde nesse momento. Veja no detalhe técnico a resposta do servidor.'],
        'server_pix'      => ['O servidor não conseguiu gerar o Pix', 'critical', 'pix',
            'O pedido de Pix chegou ao servidor, mas ele recusou ou falhou ao criar a cobrança (oferta inativa, erro no banco ou no gateway). O comprador vê erro e não paga.'],
        'gateway_query'   => ['O gateway demorou para confirmar um pagamento', 'medium', 'webhook',
            'O gateway avisou um pagamento e o sistema não conseguiu conferir na hora. O comprador não vê erro: o gateway reenvia o aviso e a conferência automática tenta de novo a cada minuto até confirmar. Só preocupa se repetir por muito tempo.'],
        'webhook_refused' => ['O aviso de pagamento foi recusado', 'critical', 'webhook',
            'O banco ou gateway avisou um pagamento, mas o sistema recusou o aviso (token errado ou pedido não encontrado). O comprador pagou e pode não receber os números.'],
        'pix_review'      => ['Pagamento em análise: valor pago menor que o cobrado', 'critical', 'pix',
            'O gateway confirmou o Pix, mas com valor MENOR que o cobrado. As cotas não foram liberadas. Confira o cobrado x pago no detalhe e decida com o cliente: devolver o valor ou completar a compra.'],
        'pix_duplicate'   => ['A mesma pessoa pagou dois Pix da mesma oferta', 'high', 'pix',
            'O comprador pagou duas vezes a mesma oferta em pouco tempo. As cotas dos dois pagamentos foram liberadas. Decida se devolve um deles.'],
        'reconciliation'  => ['A conciliação do dia encontrou divergência', 'high', 'pix',
            'A conferência diária comparou o que foi pago, o que a rifa confirmou e a comissão, e algo não fechou (aviso à rifa pendente ou recusado, Pix pago com pedido em aberto ou pagamento em análise). O detalhe lista os pedidos.'],
        'cors_origin'     => ['Um site fora da lista chamou a API', 'low', 'webhook',
            'Uma página de outro domínio chamou a API do comprador. Hoje isso ainda é liberado (CORS_MODE=report). Se o site for de um cliente ou parceiro, inclua em CORS_EXTRA_ORIGINS antes de ligar CORS_MODE=enforce; se não for, é seguro fechar.'],
        'raffle_notify'   => ['A rifa não recebeu o aviso de cotas pagas', 'critical', 'rifa',
            'O Pix foi pago, mas a plataforma da rifa não confirmou o recebimento das cotas. O comprador pagou e os números podem não aparecer na rifa.'],
        'sale_refused'    => ['A venda da rifa foi recusada pelo sistema', 'high', 'webhook',
            'A plataforma da rifa enviou uma venda, mas o sistema recusou (dados inválidos ou erro interno). Esse comprador não recebe o card da oferta.'],
        'rage_tap'        => ['O comprador toca várias vezes e nada acontece', 'high', 'oferta',
            'A pessoa tocou muitas vezes seguidas no mesmo ponto da tela, sinal de que esperava uma resposta que não veio. Pode ser botão travado, elemento que parece botão ou página lenta.'],
        'video_error'     => ['O vídeo da oferta não carregou', 'high', 'oferta',
            'O vídeo da página não abriu no aparelho do comprador. Sem o vídeo a oferta perde força. Confira o link do vídeo e o formato do arquivo.'],
        'js_error'        => ['A página da oferta teve um erro de código', 'medium', 'pagina',
            'Uma parte do código da página falhou no aparelho do comprador. Pode não ter efeito visível ou pode travar um botão. O detalhe técnico mostra a mensagem e a linha.'],
        'promise'         => ['Uma ação da página falhou sem aviso', 'medium', 'pagina',
            'Uma ação em segundo plano (carregar dados, consultar o Pix) falhou e ninguém tratou o erro. O comprador pode ficar esperando algo que não acontece.'],
        'slow_page'       => ['A página demora muito para abrir', 'medium', 'pagina',
            'A página levou muitos segundos para ficar pronta no aparelho do comprador. Em internet de celular muita gente desiste antes de ver a oferta.'],
    ];

    // ── Mascaramento ─────────────────────────────────────────────

    /** Mascara CPF, telefone e e-mail em um texto livre. */
    public static function mask(string $text): string
    {
        if ($text === '') return '';
        // E-mail: mantém só o domínio.
        $text = preg_replace('/[A-Za-z0-9._%+\-]+@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})/', '***@$1', $text) ?? $text;
        // CPF formatado ou só dígitos (11).
        $text = preg_replace('/(?<!\d)\d{3}\.?\d{3}\.?\d{3}-?\d{2}(?!\d)/', '***.***.***-**', $text) ?? $text;
        // Telefone BR: +55 (11) 91234-5678, 11912345678, (11) 1234-5678...
        $text = preg_replace('/(?<!\d)(?:\+?55[\s\-]?)?\(?\d{2}\)?[\s\-]?9?\d{4}[\s\-]?\d{4}(?!\d)/', '(**) *****-****', $text) ?? $text;
        return $text;
    }

    /** Chaves cujo valor nunca é gravado como veio. */
    private const SENSITIVE_KEYS = ['cpf', 'document', 'documento', 'cpf_cnpj', 'tax_id', 'phone', 'telefone', 'celular', 'whatsapp',
        'email', 'e-mail', 'nome', 'name', 'first_name', 'customer_name', 'token', 'password', 'senha', 'secret', 'authorization', 'api_token', 'access_token'];

    /** Mascara recursivamente um array/valor do detalhe técnico (chaves sensíveis e padrões no texto). */
    public static function maskDeep(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 6) return null;
        if (is_array($value)) {
            $out = [];
            $n = 0;
            foreach ($value as $k => $v) {
                if (++$n > 40) break;
                $key = is_string($k) ? mb_substr($k, 0, 40) : $k;
                if (is_string($k) && in_array(strtolower($k), self::SENSITIVE_KEYS, true)) {
                    $out[$key] = ($v === null || $v === '') ? $v : '[oculto]';
                    continue;
                }
                $out[$key] = self::maskDeep($v, $depth + 1);
            }
            return $out;
        }
        if (is_string($value)) {
            return self::mask(self::stripUrlParams(mb_substr($value, 0, 1000)));
        }
        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) return $value;
        return null;
    }

    /** Remove de URLs os parâmetros que podem carregar dados do comprador (mantém utm_*). */
    public static function stripUrlParams(string $text): string
    {
        return preg_replace_callback('#(https?://[^\s?"\'<>]+|/[A-Za-z0-9_\-./]*\.php|/[ofgl]/[A-Za-z0-9\-]+)\?([^\s"\'<>]*)#', function ($m) {
            parse_str(html_entity_decode($m[2]), $q);
            $keep = [];
            foreach ($q as $k => $v) {
                if (is_string($k) && str_starts_with(strtolower($k), 'utm_') && is_string($v)) $keep[$k] = mb_substr($v, 0, 60);
            }
            return $m[1] . ($keep ? '?' . http_build_query($keep) : '');
        }, $text) ?? $text;
    }

    // ── Assinatura / agrupamento ─────────────────────────────────

    /** Mensagem normalizada: sem dados pessoais, sem números variáveis, sem ids, sem parâmetros de URL. */
    public static function normalize(string $message): string
    {
        $m = self::mask(self::stripUrlParams($message));
        $m = mb_strtolower(trim($m));
        $m = preg_replace('#https?://([^/\s]+)[^\s]*#', '$1', $m) ?? $m;         // URL → só o domínio
        $m = preg_replace('/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/', '<id>', $m) ?? $m;
        $m = preg_replace('/\b(?=[0-9a-f]*\d)[0-9a-f]{12,}\b/', '<id>', $m) ?? $m; // hashes/tokens
        $m = preg_replace('/\d+(?:[.,]\d+)*/', '0', $m) ?? $m;                     // qualquer número
        $m = preg_replace('/\s+/', ' ', $m) ?? $m;
        return mb_substr($m, 0, 200);
    }

    public static function signature(string $kind, string $message, string $step): string
    {
        return sha1($kind . '|' . self::normalize($message) . '|' . $step);
    }

    public static function meta(string $kind): array
    {
        $c = self::CATALOG[$kind] ?? ['Erro desconhecido na página', 'medium', '', 'Um erro que o sistema ainda não sabe explicar. Veja o detalhe técnico.'];
        return ['title' => $c[0], 'severity' => $c[1], 'step' => $c[2], 'explanation' => $c[3]];
    }

    /** Gravidade sobe um nível quando um erro de código acontece no checkout/Pix. */
    public static function severityFor(string $kind, string $step): string
    {
        $sev = self::meta($kind)['severity'];
        if (in_array($kind, ['js_error', 'promise'], true) && in_array($step, ['checkout', 'pix'], true)) return 'high';
        return $sev;
    }

    // ── Aparelho ─────────────────────────────────────────────────

    /** @return array{device:string, browser:string, os:string} */
    public static function parseUserAgent(string $ua): array
    {
        $device = preg_match('/iPad|Tablet|(Android(?!.*Mobile))/i', $ua) ? 'tablet'
            : (preg_match('/Mobi|iPhone|iPod|Android/i', $ua) ? 'celular' : 'computador');
        $os = 'Outro';
        if (preg_match('/iPhone OS (\d+)|CPU OS (\d+)/', $ua, $m)) $os = 'iOS ' . ($m[1] ?: $m[2]);
        elseif (preg_match('/Android (\d+)/', $ua, $m)) $os = 'Android ' . $m[1];
        elseif (stripos($ua, 'Windows') !== false) $os = 'Windows';
        elseif (stripos($ua, 'Mac OS X') !== false) $os = 'macOS';
        elseif (stripos($ua, 'Linux') !== false) $os = 'Linux';
        $browser = 'Outro';
        if (preg_match('/Instagram/i', $ua)) $browser = 'Instagram';
        elseif (preg_match('/FBAN|FBAV|FB_IAB/i', $ua)) $browser = 'Facebook';
        elseif (preg_match('/TikTok|musical_ly|BytedanceWebview/i', $ua)) $browser = 'TikTok';
        elseif (preg_match('/SamsungBrowser/i', $ua)) $browser = 'Samsung Internet';
        elseif (preg_match('/EdgA?\//', $ua)) $browser = 'Edge';
        elseif (preg_match('/OPR\/|Opera/', $ua)) $browser = 'Opera';
        elseif (preg_match('/CriOS|Chrome\//', $ua)) $browser = 'Chrome';
        elseif (preg_match('/FxiOS|Firefox\//', $ua)) $browser = 'Firefox';
        elseif (preg_match('/Safari\//', $ua)) $browser = 'Safari';
        return ['device' => $device, 'browser' => $browser, 'os' => $os];
    }

    // ── Gravação ─────────────────────────────────────────────────

    /**
     * Grava um erro (agrupa) e devolve o id do grupo.
     * $e: kind, message, step, session_id, offer_id, device, browser, os, utm_source, utm_medium, utm_campaign, origin, detail(array), at (Y-m-d H:i:s UTC)
     */
    /**
     * Erros do navegador embutido do Instagram/Facebook (ponte do app com a página): não afetam a
     * oferta nem a compra e só poluem a Central de erros.
     */
    public const NOISE = '/java object is gone|error invoking postmessage|webviewjavascriptbridge|instagram_web|fbq is not defined/i';

    public static function isNoise(string $kind, string $message): bool
    {
        return in_array($kind, ['js_error', 'promise'], true) && preg_match(self::NOISE, $message) === 1;
    }

    public static function recordError(PDO $pdo, int $workspaceId, array $e): int
    {
        $kind = (string)($e['kind'] ?? 'js_error');
        if (self::isNoise($kind, (string)($e['message'] ?? ''))) return 0;
        $meta = self::meta($kind);
        $step = in_array($e['step'] ?? null, self::STEPS, true) && ($e['step'] ?? '') !== '' ? (string)$e['step'] : $meta['step'];
        $message = mb_substr(self::mask(self::stripUrlParams((string)($e['message'] ?? ''))), 0, 255);
        $sig = self::signature($kind, $message, $step);
        $now = (string)($e['at'] ?? gmdate('Y-m-d H:i:s'));
        $session = self::cleanSession((string)($e['session_id'] ?? ''));

        $sel = $pdo->prepare('SELECT id, status FROM error_groups WHERE workspace_id = ? AND signature = ?');
        $sel->execute([$workspaceId, $sig]);
        $g = $sel->fetch(PDO::FETCH_ASSOC);
        if (!$g) {
            try {
                $pdo->prepare('INSERT INTO error_groups (workspace_id, signature, kind, step, message, title, severity, status, occurrences, affected_people, first_seen_at, last_seen_at, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, \'novo\', 0, 0, ?, ?, ?, ?)')
                    ->execute([$workspaceId, $sig, $kind, $step, mb_substr(self::normalize($message), 0, 255), $meta['title'], self::severityFor($kind, $step), $now, $now, $now, $now]);
                $groupId = (int)$pdo->lastInsertId();
            } catch (\PDOException $ex) {
                // Outro processo criou o mesmo grupo ao mesmo tempo.
                $sel->execute([$workspaceId, $sig]);
                $g = $sel->fetch(PDO::FETCH_ASSOC);
                if (!$g) throw $ex;
                $groupId = (int)$g['id'];
            }
        } else {
            $groupId = (int)$g['id'];
        }

        $seen = $pdo->prepare('SELECT 1 FROM error_events WHERE group_id = ? AND session_id = ? LIMIT 1');
        $seen->execute([$groupId, $session]);
        $newPerson = $seen->fetchColumn() === false;

        self::insertEvent($pdo, $workspaceId, array_merge($e, [
            'group_id' => $groupId, 'kind' => 'error', 'event' => $kind, 'step' => $step, 'session_id' => $session,
            'detail' => array_merge(['message' => $message], is_array($e['detail'] ?? null) ? $e['detail'] : []), 'at' => $now,
        ]));

        // Resolvido que volta a acontecer reabre; ignorado continua ignorado.
        $pdo->prepare("UPDATE error_groups SET occurrences = occurrences + 1, affected_people = affected_people + ?, last_seen_at = ?, updated_at = ?,
                status = CASE WHEN status = 'resolvido' THEN 'novo' ELSE status END,
                resolved_at = CASE WHEN status = 'resolvido' THEN NULL ELSE resolved_at END
            WHERE id = ?")
            ->execute([$newPerson ? 1 : 0, $now, $now, $groupId]);
        return $groupId;
    }

    /** Grava um passo da jornada (sem grupo). */
    public static function recordJourney(PDO $pdo, int $workspaceId, array $e): void
    {
        $event = (string)($e['event'] ?? '');
        if (!in_array($event, self::JOURNEY, true)) return;
        self::insertEvent($pdo, $workspaceId, array_merge($e, ['group_id' => null, 'kind' => 'journey', 'event' => $event,
            'session_id' => self::cleanSession((string)($e['session_id'] ?? ''))]));
    }

    private static function insertEvent(PDO $pdo, int $workspaceId, array $e): void
    {
        $step = (string)($e['step'] ?? '');
        if (!in_array($step, self::STEPS, true)) $step = '';
        $detail = isset($e['detail']) && is_array($e['detail']) ? self::maskDeep($e['detail']) : null;
        $json = $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) : null;
        if ($json !== null && strlen($json) > 8000) $json = json_encode(['truncado' => true, 'message' => $detail['message'] ?? null], JSON_UNESCAPED_UNICODE);
        $s = fn($k, $len) => isset($e[$k]) && is_scalar($e[$k]) && (string)$e[$k] !== '' ? mb_substr(self::mask((string)$e[$k]), 0, $len) : null;
        $pdo->prepare('INSERT INTO error_events (group_id, workspace_id, offer_id, session_id, kind, event, step, device, browser, os, utm_source, utm_medium, utm_campaign, origin, detail, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $e['group_id'] ?? null, $workspaceId, !empty($e['offer_id']) ? (int)$e['offer_id'] : null,
                (string)$e['session_id'], (string)$e['kind'], mb_substr((string)$e['event'], 0, 32), $step,
                $s('device', 16), $s('browser', 32), $s('os', 32), $s('utm_source', 120), $s('utm_medium', 120), $s('utm_campaign', 160), $s('origin', 160),
                $json, (string)($e['at'] ?? gmdate('Y-m-d H:i:s')),
            ]);
    }

    public static function cleanSession(string $s): string
    {
        $s = preg_replace('/[^A-Za-z0-9_\-:]/', '', $s) ?? '';
        return $s !== '' ? substr($s, 0, 64) : 'anon';
    }

    /**
     * Registro de falha no servidor (uma linha nos pontos de falha). Nunca lança exceção.
     * $sessionKey: algo que identifique o comprador sem expô-lo (token do card, txid...). Vira hash.
     */
    public static function server(?PDO $pdo, ?int $workspaceId, string $kind, string $message, array $detail = [], ?string $sessionKey = null): void
    {
        try {
            $pdo = $pdo ?? \App\Database\Connection::make();
            $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
            $key = $sessionKey !== null && $sessionKey !== '' ? $sessionKey : (\App\Security\ClientIp::get() . '|' . $ua);
            $agent = self::parseUserAgent($ua);
            self::recordError($pdo, (int)($workspaceId ?? 0), [
                'kind' => $kind, 'message' => $message, 'session_id' => 'srv:' . substr(sha1($key), 0, 24),
                'offer_id' => $detail['offer_id'] ?? null, 'detail' => $detail + ['origem' => 'servidor', 'endpoint' => parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH)],
                'device' => $agent['device'], 'browser' => $agent['browser'], 'os' => $agent['os'],
            ]);
        } catch (\Throwable $e) {
            // A central de erros nunca pode derrubar o Pix nem o webhook.
        }
    }

    /**
     * Observa um endpoint inteiro com uma linha: registra exceções não tratadas e respostas de erro
     * (4xx/5xx, exceto as esperadas em $ignore) ao terminar a requisição.
     */
    public static function watch(PDO $pdo, int $workspaceId, string $kind, array $context = [], array $ignore = [405, 410]): void
    {
        try {
            $state = ['exception' => null];
            $prev = set_exception_handler(null);
            set_exception_handler(function (\Throwable $e) use (&$state, $prev) {
                $state['exception'] = $e;
                if ($prev) $prev($e); else throw $e;
            });
            register_shutdown_function(function () use ($pdo, $workspaceId, $kind, $context, $ignore, &$state) {
                $code = (int)http_response_code();
                $fatal = error_get_last();
                $isFatal = $fatal && in_array($fatal['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true);
                if ($code < 400 && !$state['exception'] && !$isFatal) return;
                if (in_array($code, $ignore, true) && !$state['exception']) return;
                $message = $state['exception'] ? get_class($state['exception']) . ': ' . $state['exception']->getMessage()
                    : ($isFatal ? 'Erro fatal: ' . $fatal['message'] : self::httpReason($code));
                $sessionKey = isset($context['session_key']) ? (string)$context['session_key'] : null;
                unset($context['session_key']);
                self::server($pdo, $workspaceId, $kind, $message, $context + ['http_status' => $code ?: 500], $sessionKey);
            });
        } catch (\Throwable $e) {
        }
    }

    public static function httpReason(int $code): string
    {
        return match ($code) {
            400 => 'Pedido inválido (HTTP 400)',
            401 => 'Token ausente ou inválido (HTTP 401)',
            403 => 'Acesso negado (HTTP 403)',
            404 => 'Oferta ou pedido não encontrado (HTTP 404)',
            409 => 'Conflito com um registro existente (HTTP 409)',
            422 => 'Dados recusados pela validação (HTTP 422)',
            429 => 'Muitas tentativas seguidas (HTTP 429)',
            503 => 'Serviço indisponível ou migração pendente (HTTP 503)',
            default => 'Falha no servidor (HTTP ' . $code . ')',
        };
    }

    /** Apaga ocorrências com mais de $days dias. Os grupos (e suas contagens) ficam. */
    public static function cleanup(PDO $pdo, int $days = 30): int
    {
        $limit = gmdate('Y-m-d H:i:s', time() - max(1, $days) * 86400);
        $st = $pdo->prepare('DELETE FROM error_events WHERE created_at < ?');
        $st->execute([$limit]);
        return $st->rowCount();
    }
}
