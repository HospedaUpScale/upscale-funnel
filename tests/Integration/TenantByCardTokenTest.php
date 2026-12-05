<?php

namespace Tests\Integration;

use App\Database\Migrator;
use App\Repositories\WorkspaceRepository;
use App\Tenancy\TenantResolver;
use PDO;
use Tests\TestCase;

/**
 * A página da oferta pode abrir num domínio que não é de nenhum cliente (ex.: o endereço do sistema).
 * Com o token do card do comprador, a venda precisa cair no workspace dono do pedido, e não no
 * workspace padrão (outro cliente).
 */
class TenantByCardTokenTest extends TestCase
{
    private function setupDb(): array
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        (new Migrator($pdo, 'sqlite', dirname(__DIR__, 2) . '/migrations'))->run();
        $ins = $pdo->prepare("INSERT INTO workspaces (type, name, slug, api_token_hash, admin_token_hash, status) VALUES ('merchant', ?, ?, ?, ?, 'active')");
        $ins->execute(['Primeiro Cliente', 'primeiro', hash('sha256', 'a1'), hash('sha256', 'b1')]);
        $first = (int)$pdo->lastInsertId();
        $ins->execute(['Garagem', 'garagem', hash('sha256', 'a2'), hash('sha256', 'b2')]);
        $garagem = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO order_access_tokens (token, workspace_id, external_order_id, expires_at) VALUES (?, ?, 'pedido-1', ?)")
            ->execute(['tk_garagem123', $garagem, date('Y-m-d H:i:s', time() + 3600)]);
        return [$pdo, $first, $garagem];
    }

    public function testSystemDomainWithCardTokenResolvesOwnerWorkspace(): void
    {
        [$pdo, $first, $garagem] = $this->setupDb();
        $resolver = new TenantResolver(new WorkspaceRepository($pdo), 'upscalefunnel.site', 'nao-existe', 'production');

        $semToken = $resolver->resolve('upscalefunnel.site');
        $this->assertTrue($semToken !== null && $semToken->id !== $garagem, 'Sem token continua no padrão.');

        $comToken = $resolver->resolve('upscalefunnel.site', null, 'tk_garagem123');
        $this->assertEquals($garagem, $comToken->id, 'Com o token do card a venda cai no workspace dono do pedido.');
    }

    public function testInvalidOrUnknownTokenFallsBackSafely(): void
    {
        [$pdo] = $this->setupDb();
        $resolver = new TenantResolver(new WorkspaceRepository($pdo), 'upscalefunnel.site', 'garagem', 'production');
        $this->assertEquals('garagem', $resolver->resolve('upscalefunnel.site', null, "x' OR 1=1 --")->slug);
        $this->assertEquals('garagem', $resolver->resolve('upscalefunnel.site', null, 'tk_inexistente')->slug);
    }

    public function testCustomDomainWinsOverCardToken(): void
    {
        [$pdo, $first] = $this->setupDb();
        $pdo->prepare("INSERT INTO custom_domains (workspace_id, domain, verification_token, status, is_primary) VALUES (?, 'oferta.primeiro.com', 'v', 'active', 1)")
            ->execute([$first]);
        $resolver = new TenantResolver(new WorkspaceRepository($pdo), 'upscalefunnel.site', 'garagem', 'production');
        // Token de outro cliente num domínio próprio não troca o workspace do domínio.
        $this->assertEquals($first, $resolver->resolve('oferta.primeiro.com', null, 'tk_garagem123')->id);
    }
}
