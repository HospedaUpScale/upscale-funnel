<?php

namespace App\Alerts;

/**
 * Avisa o time quando abre um alerta CRÍTICO: Telegram (Bot API) e/ou webhook genérico
 * (ex.: serviço de WhatsApp do time). Sem configuração não envia nada e não quebra.
 *
 * Chaves (variáveis de ambiente no EasyPanel; ou $config['alerts'][...] com o mesmo nome em minúsculas):
 *   ALERTS_TELEGRAM_BOT_TOKEN  token do bot criado no @BotFather
 *   ALERTS_TELEGRAM_CHAT_ID    id do grupo/canal do time (ex.: -1001234567890)
 *   ALERTS_WEBHOOK_URL         URL que recebe um POST JSON por alerta (serviço de WhatsApp, n8n, Make...)
 *   ALERTS_WEBHOOK_TOKEN       opcional: vai no cabeçalho "Authorization: Bearer ..."
 *   ALERTS_PANEL_URL           opcional: endereço do painel para o link da mensagem
 *                              (padrão: ALERTS_BASE_URL, APP_URL ou https://upscalefunnel.site)
 *
 * Corpo do webhook: {"event":"alert.opened","severity":"critico","client":"...","workspace_id":1,
 *   "title":"...","detail":"...","url":"https://.../hub/v2/alertas.html","text":"mensagem pronta"}
 * Nunca coloque os valores dessas chaves no código.
 */
class Notifier
{
    /** @var callable(string $url, string $body, array $headers): bool */
    private $post;

    public function __construct(private array $config = [], ?callable $post = null)
    {
        $this->post = $post ?? [self::class, 'httpPost'];
    }

    private function opt(string $env): string
    {
        $v = $this->config['alerts'][strtolower($env)] ?? null;
        if ($v === null || $v === '') $v = getenv($env);
        return trim((string)($v ?: ''));
    }

    public function telegramReady(): bool
    {
        return $this->opt('ALERTS_TELEGRAM_BOT_TOKEN') !== '' && $this->opt('ALERTS_TELEGRAM_CHAT_ID') !== '';
    }

    public function webhookReady(): bool
    {
        return (bool)filter_var($this->opt('ALERTS_WEBHOOK_URL'), FILTER_VALIDATE_URL);
    }

    public function enabled(): bool
    {
        return $this->telegramReady() || $this->webhookReady();
    }

    /** Canais configurados (para o painel mostrar), sem expor valores. */
    public function channels(): array
    {
        return ['telegram' => $this->telegramReady(), 'webhook' => $this->webhookReady()];
    }

    public function panelUrl(): string
    {
        $b = $this->opt('ALERTS_PANEL_URL') ?: $this->opt('ALERTS_BASE_URL') ?: $this->opt('APP_URL') ?: 'https://upscalefunnel.site';
        return rtrim($b, '/');
    }

    public function message(array $a): string
    {
        $sev = ['critico' => 'CRÍTICO', 'atencao' => 'ATENÇÃO', 'aviso' => 'AVISO'][$a['severity'] ?? ''] ?? 'ALERTA';
        $client = trim((string)($a['workspace_name'] ?? '')) ?: 'Agência';
        $link = $this->panelUrl() . (!empty($a['action_url']) ? $a['action_url'] : '/hub/v2/alertas.html');
        return $sev . ' · ' . $client . "\n" . $a['title'] . "\n" . trim((string)($a['detail'] ?? '')) . "\n" . $link;
    }

    /** Envia por todos os canais configurados. true se pelo menos um aceitou. */
    public function send(array $alert): bool
    {
        if (!$this->enabled()) return false;
        $text = $this->message($alert);
        $ok = false;
        if ($this->telegramReady()) {
            $url = 'https://api.telegram.org/bot' . $this->opt('ALERTS_TELEGRAM_BOT_TOKEN') . '/sendMessage';
            $body = json_encode(['chat_id' => $this->opt('ALERTS_TELEGRAM_CHAT_ID'), 'text' => $text, 'disable_web_page_preview' => true], JSON_UNESCAPED_UNICODE);
            $ok = $this->call($url, $body, ['Content-Type: application/json']) || $ok;
        }
        if ($this->webhookReady()) {
            $headers = ['Content-Type: application/json'];
            if ($t = $this->opt('ALERTS_WEBHOOK_TOKEN')) $headers[] = 'Authorization: Bearer ' . $t;
            $body = json_encode([
                'event'        => 'alert.opened',
                'severity'     => $alert['severity'] ?? null,
                'client'       => $alert['workspace_name'] ?? null,
                'workspace_id' => isset($alert['workspace_id']) ? (int)$alert['workspace_id'] : null,
                'title'        => $alert['title'] ?? '',
                'detail'       => $alert['detail'] ?? '',
                'url'          => $this->panelUrl() . ($alert['action_url'] ?? '/hub/v2/alertas.html'),
                'text'         => $text,
            ], JSON_UNESCAPED_UNICODE);
            $ok = $this->call($this->opt('ALERTS_WEBHOOK_URL'), $body, $headers) || $ok;
        }
        return $ok;
    }

    private function call(string $url, string $body, array $headers): bool
    {
        try {
            return (bool)call_user_func($this->post, $url, $body, $headers);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function httpPost(string $url, string $body, array $headers): bool
    {
        if (!function_exists('curl_init')) return false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 8,
        ]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $code >= 200 && $code < 300;
    }
}
