<?php
/**
 * Raiz (/) e /index.html: a página da experiência do comprador.
 * No domínio do cliente só abre com o link da compra (token); no domínio do sistema, como sempre.
 */
require_once __DIR__ . '/api/bootstrap.php';

\App\Support\PrivateAccess::guard($pdo, $config, '/');

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: public, max-age=300');
header('Content-Security-Policy: frame-ancestors *;');
header('Access-Control-Allow-Origin: *');
readfile(__DIR__ . '/index.html');
