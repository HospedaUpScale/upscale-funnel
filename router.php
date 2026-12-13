<?php
// ==============================================================================
// Roteador para Servidor Local de Desenvolvimento PHP (php -S 127.0.0.1:8000)
// ==============================================================================

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$file = __DIR__ . $uri;

if ($uri === '/hub/v2/login.html' || preg_match('#^/(admin|entrar)(/|$)#', $uri)) {
    require __DIR__ . '/gate.php';
    return;
}

if ($uri === '/') {
    require __DIR__ . '/funnel.php';
    return;
}

// 1. Se for um arquivo estático existente (.html, .css, .js, .png, etc.), serve direto
if ($uri !== '/' && file_exists($file) && !is_dir($file)) {
    return false;
}

// 2. Se for uma pasta existente e tiver index.html ou index.php
if (is_dir($file)) {
    $indexPath = rtrim($file, '/\\') . DIRECTORY_SEPARATOR . 'index.html';
    if (file_exists($indexPath)) {
        require $indexPath;
        return;
    }
    $indexPathPhp = rtrim($file, '/\\') . DIRECTORY_SEPARATOR . 'index.php';
    if (file_exists($indexPathPhp)) {
        require $indexPathPhp;
        return;
    }
}

// 3. Rotas específicas da API (com ou sem extensão .php)
if (strpos($uri, '/api') === 0) {
    // Checa se existe arquivo .php direto correspondente
    $phpFile = __DIR__ . rtrim($uri, '/') . '.php';
    if (file_exists($phpFile)) {
        require $phpFile;
        return;
    }

    // Rotas da API DX Hub / Sorteamos padrão
    require __DIR__ . '/api/index.php';
    return;
}

// 3.4 Sala da live (/l/{slug})
if (preg_match('#^/l/([a-z0-9-]+)/?$#i', $uri, $matches)) {
    $_GET['live_slug'] = $matches[1];
    require __DIR__ . '/live.php';
    return;
}

// 3.45 Comunidade VIP no fim do fluxo (/g/{slug})
if (preg_match('#^/g/([a-z0-9-]+)/?$#i', $uri, $matches)) {
    $_GET['community_slug'] = $matches[1];
    require __DIR__ . '/community.php';
    return;
}

// 3.46 Relatório do cliente + fatura com Pix (/r/{token})
if (preg_match('#^/r/([A-Za-z0-9_-]+)/?$#', $uri, $matches)) {
    $_GET['report_token'] = $matches[1];
    require __DIR__ . '/report.php';
    return;
}

// 3.5 Rota pública de Oferta de Raspadinha (/o/{slug})
if (preg_match('#^/o/([a-z0-9-]+)/?$#i', $uri, $matches)) {
    $_GET['offer_slug'] = $matches[1];
    require __DIR__ . '/offer-public.php';
    return;
}

// 4. Funis publicados em URL amigável (/f/{slug} ou /{slug})
if (preg_match('#^/f/([a-z0-9-]+)/?$#i', $uri, $matches)) {
    $_GET['slug'] = $matches[1];
    require __DIR__ . '/funnel.php';
    return;
}

if (preg_match('#^/([a-z0-9-]+)/?$#i', $uri, $matches)) {
    $potentialSlug = strtolower($matches[1]);
    $reserved = ['api', 'hub', 'assets', 'css', 'js', 'documentacao', 'migrations', 'scripts', 'src', 'storage', 'config', 'vendor', 'f'];
    if (!in_array($potentialSlug, $reserved, true) && !file_exists(__DIR__ . '/' . $potentialSlug)) {
        $_GET['slug'] = $potentialSlug;
        require __DIR__ . '/funnel.php';
        return;
    }
}

// 5. Fallback padrão
return false;

