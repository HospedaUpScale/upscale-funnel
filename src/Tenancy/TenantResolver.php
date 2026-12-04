<?php

namespace App\Tenancy;

use App\Repositories\WorkspaceRepository;

class TenantResolver
{
    public function __construct(
        private WorkspaceRepository $workspaceRepo,
        private string $baseDomain,
        private string $defaultSlug,
        private string $appEnv = 'local'
    ) {}

    public function resolve(?string $host = null, ?string $debugOverride = null, ?string $cardToken = null): ?Workspace
    {
        // 1. Debug / Local query override
        if ($this->appEnv === 'local' && !empty($debugOverride)) {
            $ws = $this->workspaceRepo->findBySlug($debugOverride);
            if ($ws) return $ws;
        }

        if (empty($host)) {
            $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        }

        // Strip port if present (e.g. 127.0.0.1:8000 -> 127.0.0.1)
        $cleanHost = strtolower(explode(':', $host)[0]);

        // 2. Exact match on custom_domain
        $ws = $this->workspaceRepo->findByCustomDomain($cleanHost);
        if ($ws) {
            return $ws;
        }

        // 3. Subdomain extraction against base_domain (e.g. cliente1.vendedorsincero.pro)
        $base = strtolower($this->baseDomain);
        if (str_ends_with($cleanHost, '.' . $base)) {
            $subdomain = substr($cleanHost, 0, -strlen('.' . $base));
            if (!empty($subdomain)) {
                $ws = $this->workspaceRepo->findBySlug($subdomain);
                if ($ws) return $ws;
            }
        }

        // 4. If cleanHost is itself a slug (e.g. in test env or header)
        $ws = $this->workspaceRepo->findBySlug($cleanHost);
        if ($ws) {
            return $ws;
        }

        // 4b. Domínio que não é de nenhum cliente (ex.: o endereço do sistema), mas com o token do card
        //     do comprador: o pedido diz o workspace. Sem isso a venda caía no workspace padrão
        //     (outro cliente), com oferta, Pix de teste e retorno das cotas errados.
        if (!empty($cardToken)) {
            $ws = $this->workspaceRepo->findByCardToken($cardToken);
            if ($ws) return $ws;
        }

        // 5. Default workspace fallback (especially for localhost / dev server)
        $ws = $this->workspaceRepo->findBySlug($this->defaultSlug);
        if ($ws) {
            return $ws;
        }

        // 6. Último recurso: primeiro workspace ativo existente.
        // Evita "Workspace not found" quando o domínio/slug não batem com o padrão
        // (ex.: banco novo cujo workspace tem outro slug). Garante que o Hub e as
        // ofertas funcionem desde o primeiro deploy, com um único workspace.
        foreach ($this->workspaceRepo->all() as $candidate) {
            if (($candidate->status ?? 'active') === 'active') {
                return $candidate;
            }
        }

        return null;
    }
}
