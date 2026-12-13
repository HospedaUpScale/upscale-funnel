<?php

require_once __DIR__ . '/../bootstrap.php';

use App\Auth\AdminAuth;
use App\Auth\AuthSessionRepository;
use App\Http\JsonResponse;
use App\Repositories\UserRepository;
use App\Security\RateLimiter;

if ($request->method() !== 'POST') {
    JsonResponse::error('Method not allowed. Use POST.', 405);
}

// IP sem confiar em cabeçalho escolhido pelo cliente (antes bastava trocar X-Forwarded-For a cada tentativa).
$ip = \App\Security\ClientIp::get();
$rateLimiter = new RateLimiter();
$rateKey = 'login_ip_' . $ip;

$input = $request->all();
$type = strtolower(trim((string) ($input['type'] ?? '')));
$username = trim((string) ($input['username'] ?? $input['email'] ?? ''));
$password = trim((string) ($input['password'] ?? ''));
$directToken = trim((string) ($input['token'] ?? ''));
// Painel novo: a sessão vai só no cookie HttpOnly e o token não volta no JSON (o JavaScript nunca o vê).
$GLOBALS['loginCookieOnly'] = ($input['session'] ?? '') === 'cookie';

/** Grava a sessão no cookie e devolve o token para o JSON (vazio quando o painel pediu sessão só em cookie). */
function login_session_token(array $session): ?string
{
    \App\Auth\AdminCookie::set($session['token'], $session['expires_at']);
    return !empty($GLOBALS['loginCookieOnly']) ? null : $session['token'];
}

$superAdminToken = (string) ($config['super_admin_token'] ?? '');
$otp = trim((string) ($input['otp'] ?? ''));

/** Senha certa, falta o código do app autenticador: o painel mostra o campo e reenvia com "otp". */
function login_need_otp(): void
{
    JsonResponse::send(['status' => 'otp_required', 'message' => 'Digite o código de 6 dígitos do app autenticador (ou um código de recuperação).'], 401);
}

/**
 * Senha certa, perfil que exige duas etapas e ainda sem o app cadastrado: devolve o QR para ler agora.
 * O painel mostra o QR, pede o código e reenvia o login com "otp" (que ativa e entra).
 */
function login_need_otp_setup(\App\Auth\TwoFactor $tf, int $userId, string $email): void
{
    $r = $tf->setup($userId, $email);
    JsonResponse::send([
        'status'  => 'otp_setup_required',
        'message' => 'Para este acesso a verificação em duas etapas é obrigatória. Leia o QR no app autenticador '
                   . '(Google Authenticator, Authy, 1Password…) e digite o código de 6 dígitos.',
        'secret'  => $r['secret'],
        'uri'     => $r['uri'],
        'qr_svg'  => \App\Pix\QrCode\SvgQrEncoder::encode($r['uri'], 200),
    ], 401);
}

/** Códigos de recuperação gerados no cadastro feito durante o login (mostrados uma vez, na resposta de sucesso). */
function login_recovery_extra(): array
{
    return !empty($GLOBALS['loginRecoveryCodes']) ? ['recovery_codes' => $GLOBALS['loginRecoveryCodes']] : [];
}

/** Master do ambiente (token fixo / ADMIN_PASSWORD): com duas etapas obrigatórias, só entra com ADMIN_TOTP_SECRET. */
function login_env_master_2fa(string $otp, RateLimiter $limiter, string $key, ?string $accountKey = null): void
{
    if (\App\Auth\TwoFactor::envMasterSecret() === '') {
        if (\App\Auth\TwoFactor::required('super_admin')) {
            login_fail('O acesso master do ambiente exige a verificação em duas etapas: configure ADMIN_TOTP_SECRET no servidor '
                . 'ou entre com seu e-mail e senha de super admin.', $limiter, $key);
        }
        return;
    }
    if ($otp === '') {
        login_need_otp();
    }
    if (!\App\Auth\TwoFactor::checkEnvMaster($otp)) {
        if ($accountKey) $limiter->hit($accountKey);
        login_fail('Código de verificação incorreto.', $limiter, $key);
    }
}

// Sem bloqueio de acesso: erros seguidos só deixam cada nova resposta de erro um pouco mais lenta
// (veja login_fail), o que atrapalha quem tenta adivinhar senhas sem trancar quem errou a senha.

function login_fail(string $message, ?RateLimiter $limiter = null, ?string $key = null): void
{
    $attempts = 0;
    if ($limiter && $key) {
        // Zera a contagem 15 minutos depois do primeiro erro (efeito de isTooManyAttempts).
        $limiter->isTooManyAttempts($key, 1, 900);
        $attempts = $limiter->hit($key);
    }
    // 0,4 s por erro; a partir do 6º erro seguido, +0,3 s por erro, até no máximo 2 s.
    $delayMs = 400 + max(0, $attempts - 5) * 300;
    usleep(min(2000, $delayMs) * 1000);
    JsonResponse::error($message, 401);
}

/**
 * Cria uma sessão master com validade (em vez de entregar o SUPER_ADMIN_TOKEN ao navegador)
 * e responde com a lista de workspaces.
 */
function login_master_success(PDO $pdo, int $userId, string $name, string $email): void
{
    $session = (new AuthSessionRepository($pdo))->create($userId, 0, 'super_admin', 12);
    \App\Hub\Team::touchLogin($pdo, $userId);

    $allWs = (new \App\Repositories\WorkspaceRepository($pdo))->all();
    $wsList = array_map(fn($w) => [
        'id'   => $w->id,
        'name' => $w->name,
        'slug' => $w->slug,
        'type' => $w->type,
    ], $allWs);

    JsonResponse::send([
        'status'     => 'success',
        'token'      => login_session_token($session),
        'expires_at' => $session['expires_at'],
        'role'       => 'super_admin',
        'login_type' => 'master',
        'user'       => [
            'name'  => $name,
            'email' => $email,
            'role'  => 'super_admin',
        ],
        // Workspace de pouso: prefere o "Admin upScale" (slug admin-upscale),
        // depois qualquer outro do tipo super_admin, por fim o primeiro da lista.
        'workspace' => (function () use ($wsList) {
            foreach ($wsList as $w) { if (($w['slug'] ?? '') === 'admin-upscale') return $w; }
            foreach ($wsList as $w) { if (($w['type'] ?? '') === 'super_admin') return $w; }
            return $wsList[0] ?? ['id' => 1, 'name' => 'upScale Hub Global', 'slug' => 'global'];
        })(),
        'workspaces' => $wsList,
    ] + login_recovery_extra());
}

// 1. Login direto por token administrativo (avançado)
if ($directToken !== '') {
    $adminAuth = new AdminAuth($wsRepo, $superAdminToken);
    $auth = $adminAuth->authenticate($directToken);
    if (!$auth) {
        login_fail('Token administrativo inválido.', $rateLimiter, $rateKey);
    }

    // Token master fixo: nunca volta para o navegador. Vira uma sessão master de 12 h (cookie), como o login por senha,
    // e respeita a verificação em duas etapas do master do ambiente (ADMIN_TOTP_SECRET).
    if ($auth['role'] === 'super_admin' && !isset($auth['user_id'])) {
        login_env_master_2fa($otp, $rateLimiter, $rateKey);
        $rateLimiter->clear($rateKey);
        login_master_success($pdo, 0, 'upScale Master', 'token');
    }

    $rateLimiter->clear($rateKey);

    JsonResponse::send([
        'status' => 'success',
        'token'  => $directToken,
        'role'   => $auth['role'],
        'login_type' => $auth['role'] === 'super_admin' ? 'master' : 'client',
        'user'   => [
            'name'  => $auth['role'] === 'super_admin' ? 'upScale Master' : ($auth['workspace']->name ?? 'Administrador'),
            'email' => '',
            'role'  => $auth['role'],
        ],
    ]);
}

if ($username === '' || $password === '') {
    JsonResponse::error('Informe usuário e senha.', 400);
}

// Limite por conta (independe do IP): 10 senhas erradas em 15 minutos pausam aquele acesso até a janela
// fechar. O master do ambiente ainda entra pelo SUPER_ADMIN_TOKEN, se precisar.
$accountKey = 'login_acct_' . sha1(strtolower($username));
if ($rateLimiter->isTooManyAttempts($accountKey, 10, 900)) {
    $mins = max(1, (int) ceil($rateLimiter->availableIn($accountKey, 900) / 60));
    JsonResponse::error("Muitas tentativas com este acesso. Tente de novo em {$mins} min.", 429);
}

// 2. Login MASTER (administração global da upScale)
// Credenciais do ambiente servem para instalações sem o administrador persistido.
// Sem ADMIN_PASSWORD configurado, o login master por senha fica desativado.
if ($type === '' || $type === 'master') {
    $masterPass = (string) ($config['admin_password'] ?? '');
    $masterIds = array_values(array_filter(array_map(
        fn($v) => strtolower(trim((string) $v)),
        [$config['admin_user'] ?? '', $config['admin_email'] ?? '']
    )));

    $configuredEmail = trim((string) ($config['admin_email'] ?? ''));
    $storedMaster = $configuredEmail !== '' && (new UserRepository($pdo))->findByEmail($configuredEmail);
    if ($storedMaster && in_array(strtolower($username), $masterIds, true)) {
        $username = $configuredEmail;
    }

    $isMaster = !$storedMaster && $masterPass !== ''
        && in_array(strtolower($username), $masterIds, true)
        && hash_equals($masterPass, $password);

    if ($isMaster) {
        login_env_master_2fa($otp, $rateLimiter, $rateKey, $accountKey);
        $rateLimiter->clear($rateKey);
        $rateLimiter->clear($accountKey);
        login_master_success($pdo, 0, 'upScale Master', $username);
    }

    // Não para aqui: Super admins cadastrados pelo painel (e-mail + senha) também entram pela aba Master.
}

// 3. Login de CLIENTE / PARCEIRO (e-mail + senha vinculados a um workspace)
$users = new UserRepository($pdo);
$user = $users->findByEmail($username);

if (!$user || empty($user['password_hash']) || !password_verify($password, $user['password_hash'])) {
    $rateLimiter->hit($accountKey);
    login_fail($type === 'client'
        ? 'E-mail ou senha incorretos. Confira os dados enviados pela sua agência.'
        : 'Usuário ou senha incorretos. Verifique suas credenciais.', $rateLimiter, $rateKey);
}

$memberships = $users->activeMemberships((int) $user['id']);
// Equipe da agência (Gestor de contas / Operador): pode não ter vínculo com workspace nenhum.
$teamRole = \App\Auth\Access::teamRole($pdo, (int) $user['id']);
if (!$memberships && !$teamRole) {
    login_fail('Este usuário não possui acesso a nenhum workspace ativo. Fale com o administrador.', $rateLimiter, $rateKey);
}

// Usuário com perfil super_admin recebe uma sessão master.
// Regra: o acesso master vem do workspace administrativo; vínculo de cliente nunca abre os outros painéis.
// Exceção de segurança: se o sistema ainda não tem workspace administrativo (banco antigo),
// o papel super_admin continua valendo para ninguém perder o acesso.
$hasAdminWorkspace = (bool) $users->adminWorkspaceId();
$hasSuperAdmin = false;
foreach ($memberships as $m) {
    if ($m['membership_role'] === 'super_admin' && (($m['workspace_type'] ?? '') === 'super_admin' || !$hasAdminWorkspace)) {
        $hasSuperAdmin = true;
        break;
    }
}

// Verificação em duas etapas: quem ativou no painel digita o código do app (ou um de recuperação);
// super_admin e equipe sem o app cadastrado cadastram aqui mesmo, antes de entrar (obrigatório).
$twoFactor = new \App\Auth\TwoFactor($pdo);
$loginRole = $hasSuperAdmin ? 'super_admin' : ($teamRole ?: 'client');
if ($twoFactor->enabled((int) $user['id'])) {
    if ($otp === '') {
        login_need_otp();
    }
    if (!$twoFactor->check((int) $user['id'], $otp)) {
        $rateLimiter->hit($accountKey);
        login_fail('Código de verificação incorreto.', $rateLimiter, $rateKey);
    }
} elseif (\App\Auth\TwoFactor::required($loginRole)) {
    if ($otp === '') {
        login_need_otp_setup($twoFactor, (int) $user['id'], (string) $user['email']);
    }
    try {
        $GLOBALS['loginRecoveryCodes'] = $twoFactor->confirm((int) $user['id'], $otp);
    } catch (\InvalidArgumentException $e) {
        $rateLimiter->hit($accountKey);
        login_fail($e->getMessage(), $rateLimiter, $rateKey);
    } catch (\RuntimeException $e) {
        login_need_otp_setup($twoFactor, (int) $user['id'], (string) $user['email']);
    }
}

if ($hasSuperAdmin) {
    $rateLimiter->clear($rateKey);
    $rateLimiter->clear($accountKey);
    login_master_success($pdo, (int) $user['id'], $user['name'] ?: 'upScale Master', $user['email']);
}

if ($teamRole) {
    $session = (new AuthSessionRepository($pdo))->create((int) $user['id'], 0, $teamRole, 12);
    \App\Hub\Team::touchLogin($pdo, (int) $user['id']);
    $rateLimiter->clear($rateKey);
    $rateLimiter->clear($accountKey);
    $assigned = \App\Auth\Access::assignedWorkspaceIds($pdo, (int) $user['id']);
    $wsList = [];
    foreach ($assigned as $wid) {
        $w = $wsRepo->findById($wid);
        if ($w) $wsList[] = ['id' => $w->id, 'name' => $w->name, 'slug' => $w->slug, 'type' => $w->type];
    }
    JsonResponse::send([
        'status'     => 'success',
        'token'      => login_session_token($session),
        'expires_at' => $session['expires_at'],
        'role'       => $teamRole,
        'login_type' => 'team',
        // A equipe usa só o painel novo (os endpoints antigos não aceitam esses papéis).
        'redirect'   => '/hub/v2/index.html',
        'user'       => ['name' => $user['name'], 'email' => $user['email'], 'role' => $teamRole],
        'workspace'  => $wsList[0] ?? null,
        'workspaces' => $wsList,
    ] + login_recovery_extra());
}

// Daqui em diante só vínculos de cliente (o administrativo já saiu acima como master).
$memberships = array_values(array_filter($memberships, fn($m) => ($m['workspace_type'] ?? '') !== 'super_admin' && $m['membership_role'] !== 'super_admin'));
if (!$memberships) {
    login_fail('Este usuário não possui acesso a nenhum workspace ativo. Fale com o administrador.', $rateLimiter, $rateKey);
}

$wanted = (int) ($input['workspace_id'] ?? 0);
$chosen = $memberships[0];
foreach ($memberships as $m) {
    if ($wanted > 0 && (int) $m['workspace_id'] === $wanted) {
        $chosen = $m;
        break;
    }
}

$role = $chosen['membership_role'] === 'partner_admin' ? 'partner_admin' : 'merchant_admin';
$session = (new AuthSessionRepository($pdo))->create((int) $user['id'], (int) $chosen['workspace_id'], $role, max(1, (int) (getenv('ADMIN_SESSION_HOURS') ?: 72)));

$rateLimiter->clear($rateKey);
$rateLimiter->clear($accountKey);


JsonResponse::send([
    'status' => 'success',
    'token'  => login_session_token($session),
    'role'   => $role,
    'login_type' => 'client',
    'expires_at' => $session['expires_at'],
    'user'   => [
        'name'  => $user['name'],
        'email' => $user['email'],
        'role'  => $role,
    ],
    'workspace' => [
        'id'   => (int) $chosen['workspace_id'],
        'name' => $chosen['workspace_name'],
        'slug' => $chosen['workspace_slug'],
    ],
    'workspaces' => array_map(fn($m) => [
        'id'   => (int) $m['workspace_id'],
        'name' => $m['workspace_name'],
    ], $memberships),
]);
