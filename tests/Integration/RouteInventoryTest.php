<?php

namespace Tests\Integration;

use App\Security\RouteInventory;
use Tests\TestCase;

/** Toda rota do admin autentica (exceto entrar/sair/recuperar senha) e o inventário publicado está em dia. */
class RouteInventoryTest extends TestCase
{
    public function testEveryAdminRouteAuthenticates(): void
    {
        $rows = RouteInventory::scan(realpath(__DIR__ . '/../..'));
        $this->assertTrue(count($rows) > 50, 'Inventário encontrou as rotas.');
        $bad = array_column(array_filter($rows, fn($r) => $r['risk'] === 'sem_auth_admin'), 'route');
        $this->assertEquals([], $bad, 'Rota nova em api/admin sem autenticação.');
    }

    public function testHeuristicsRecognizeTheProjectPatterns(): void
    {
        $r = RouteInventory::analyze('api/admin/x.php', "\$auth = (new AdminAuth(\$wsRepo, ''))->authenticate(\$t);\nif (!\$auth && (\$config['app_env'] ?? 'production') !== 'local') {}\nif ((\$auth['role'] ?? '') !== 'super_admin') {}");
        $this->assertEquals('so_adminauth', $r['risk']);
        $this->assertTrue($r['role_check']);
        $this->assertTrue($r['local_bypass']);
        $r = RouteInventory::analyze('api/admin/y.php', "\$auth = Access::requireAuth(\$wsRepo, \$config); Access::require(\$auth, 'offers.edit');");
        $this->assertEquals('ok', $r['risk']);
        $this->assertEquals(['offers.edit'], $r['perms']);
        $this->assertEquals('sem_auth_admin', RouteInventory::analyze('api/admin/z.php', '<?php echo 1;')['risk']);
    }

    public function testPublishedInventoryIsUpToDate(): void
    {
        $root = realpath(__DIR__ . '/../..');
        $doc = (string)@file_get_contents($root . '/docs/seguranca/inventario-rotas.md');
        $fresh = RouteInventory::markdown(RouteInventory::scan($root));
        $norm = fn($s) => str_replace("\r\n", "\n", $s);
        $this->assertTrue($norm($doc) === $norm($fresh), 'docs/seguranca/inventario-rotas.md desatualizado: rode php scripts/routes-inventory.php');
    }
}
