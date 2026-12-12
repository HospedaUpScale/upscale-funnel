<?php
// upScale — Inventário de autenticação das rotas (plano, tarefa 2.1).
// Lê cada arquivo PHP servido (api/** e os .php da raiz) e aponta, por heurística de código,
// como a rota autentica, que papel/permissão confere e se limita o acesso ao cliente certo.
// Não executa nada: só lê o código. Gera docs/seguranca/inventario-rotas.md.
//   php scripts/routes-inventory.php            grava o arquivo
//   php scripts/routes-inventory.php --check    sai com erro se uma rota do admin não tiver autenticação

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
require_once $root . '/src/Security/RouteInventory.php';

$rows = \App\Security\RouteInventory::scan($root);

if (in_array('--check', $argv, true)) {
    $bad = array_filter($rows, fn($r) => $r['risk'] === 'sem_auth_admin');
    foreach ($bad as $r) fwrite(STDERR, "Rota do admin sem autenticação: {$r['route']}\n");
    exit($bad ? 1 : 0);
}

$out = $root . '/docs/seguranca/inventario-rotas.md';
file_put_contents($out, \App\Security\RouteInventory::markdown($rows));
echo 'Inventário gravado em docs/seguranca/inventario-rotas.md (' . count($rows) . " rotas)\n";
