<?php

namespace Tests\Integration;

use Tests\TestCase;

/**
 * A documentação pública (documentacao/API_UPSCALE.html) não pode prometer o que o código não faz.
 * Falha a suíte quando a doc cita um endereço que não existe, um campo de resposta/aviso que o código
 * não devolve, ou quando somem as proteções do nginx (endereços sem .php, arquivos internos).
 *
 * Mudou a API? Atualize a doc no mesmo PR — este teste avisa se esquecer.
 */
class DocsContractTest extends TestCase
{
    private string $root;
    private string $doc;

    protected function setUp(): void
    {
        $this->root = realpath(__DIR__ . '/../..');
        $this->doc = (string)file_get_contents($this->root . '/documentacao/API_UPSCALE.html');
    }

    private function src(string $rel): string
    {
        return (string)file_get_contents($this->root . '/' . $rel);
    }

    public function testEveryEndpointInThePublicDocExists(): void
    {
        preg_match_all('#/api/[A-Za-z0-9_./-]+#', $this->doc, $m);
        $paths = array_unique($m[0]);
        $this->assertTrue(count($paths) >= 4, 'A doc pública cita os endereços da API.');
        foreach ($paths as $p) {
            $file = $this->root . (str_ends_with($p, '.php') ? $p : $p . '.php');
            $this->assertTrue(is_file($file), "A doc cita $p, mas $file não existe.");
        }
    }

    public function testSaleResponseFieldsInDocAreReturnedByTheWebhook(): void
    {
        $code = $this->src('api/v1/webhook.php');
        foreach (['duplicate', 'warning', 'campaign_id', 'offer_available', 'callback', 'token', 'order_id', 'card_url', 'button_url',
                  'button_html', 'back_url', 'iframe_url', 'iframe_snippet', 'buyer', 'first_name', 'offer', 'quota_count'] as $k) {
            $this->assertTrue(str_contains($this->doc, '"' . $k . '"'), "Campo $k some da doc.");
            $this->assertTrue(str_contains($code, "'" . $k . "'"), "A doc promete $k na resposta da venda, mas webhook.php não devolve.");
        }
        foreach (['raffle_campaign_id', 'campaign_title', 'callback_url', 'callback_key', 'back_url', 'customer_cpf', 'pedido_id', 'chave_retorno'] as $in) {
            $this->assertTrue(str_contains($code, "'" . $in . "'"), "A doc aceita $in na venda, mas webhook.php não lê.");
        }
        $this->assertTrue(str_contains($code, "'Token válido.'"), 'Mensagem do teste de token igual à doc.');
    }

    public function testQuotasPaidNoticeMatchesDoc(): void
    {
        $code = $this->src('src/Support/RafflePostback.php');
        foreach (['event', 'order_id', 'raffle_order_id', 'external_order_id', 'campaign', 'external_campaign_id', 'offer', 'role',
                  'customer', 'quotas_awarded', 'amount_paid', 'paid_at'] as $k) {
            $this->assertTrue(str_contains($code, "'" . $k . "'"), "A doc promete $k no aviso, mas RafflePostback não envia.");
        }
        foreach (['User-Agent: upScale-Postback/1.0', 'X-Upscale-Event', 'Authorization: Bearer', 'X-Upscale-Signature: sha256='] as $h) {
            $this->assertTrue(str_contains($code, $h), "Cabeçalho $h da doc não está no envio.");
        }
        $this->assertTrue(str_contains($code, 'CURLOPT_TIMEOUT => 5') && str_contains($code, '$i <= 3'), 'Doc: 3 tentativas, 5 s.');
        $this->assertTrue(str_contains($code, '$code !== 408 && $code !== 429'), 'Doc: 408/429 tentam de novo.');
    }

    public function testRaffleEventsMatchDoc(): void
    {
        $code = $this->src('src/Raffle/RaffleEvents.php') . $this->src('api/v1/raffle-events.php');
        foreach (['order.paid', 'order.expired', 'order.create', 'user.create', 'HTTP_X_AUTH_WEBHOOK', 'createdAt', 'discountCode', 'buyer_hash'] as $k) {
            $this->assertTrue(str_contains($code, $k), "Eventos da rifa: a doc cita $k, o código não.");
        }
        $this->assertFalse(str_contains($this->src('src/Raffle/RaffleEvents.php'), "'buyer_phone'    =>"), 'Doc: comprador só por hash.');
    }

    public function testNginxKeepsDocPromisesAndHidesInternalFiles(): void
    {
        $ngx = $this->src('deploy/nginx.conf');
        $this->assertTrue(str_contains($ngx, 'rewrite ^(.*)$ $1.php last;'), 'Doc: endereços funcionam sem .php.');
        $this->assertTrue(str_contains($ngx, 'location ~* \\.md$ { return 404; }'), 'Markdown interno não pode ser servido.');
        foreach (['tests', 'deploy', 'docs', 'DESIGN', 'Dockerfile'] as $dir) {
            $this->assertTrue((bool)preg_match('#location ~ \^/\([^)]*\b' . preg_quote($dir, '#') . '\b#', $ngx), "Pasta $dir precisa estar bloqueada.");
        }
        $publicDocs = array_values(array_diff(scandir($this->root . '/documentacao'), ['.', '..']));
        sort($publicDocs);
        $this->assertEquals(['API_UPSCALE.html', 'index.html'], $publicDocs, 'Só a doc atual fica em /documentacao (o resto vai para docs/legado).');
    }
}
