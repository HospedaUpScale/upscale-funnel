<?php

namespace App\Partners;

use App\Repositories\UserRepository;
use PDO;

/**
 * Cadastro do parceiro por link. Cada parceiro tem um link (/hub/v2/cadastro-parceiro.html?t=…).
 * Quem abre cria a própria conta (nome, e-mail, WhatsApp, senha escolhida por ela) e o pedido fica
 * "aguardando"; só vira login do painel do parceiro quando a upScale aceita em Parceiros.
 * A senha nunca é vista por ninguém: guardamos só o hash, que passa direto para o login aceito.
 */
final class Signups
{
    public static function link(string $token): string
    {
        return '/hub/v2/cadastro-parceiro.html?t=' . $token;
    }

    /** Link de entrada do parceiro (abre o login, que fica escondido para os outros). */
    public static function loginLink(string $token): string
    {
        return '/entrar/' . $token;
    }

    /** Devolve o token do link do parceiro, criando um na primeira vez (ou um novo com $renew). */
    public static function token(PDO $pdo, int $partnerId, bool $renew = false): string
    {
        $st = $pdo->prepare('SELECT signup_token FROM partner_profiles WHERE partner_id = ?');
        $st->execute([$partnerId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new \InvalidArgumentException('Parceiro não encontrado.');
        $t = (string)($row['signup_token'] ?? '');
        if ($t === '' || $renew) {
            $t = bin2hex(random_bytes(16));
            $pdo->prepare('UPDATE partner_profiles SET signup_token = ? WHERE partner_id = ?')->execute([$t, $partnerId]);
            Audit::log($pdo, 'access', $renew ? 'signup_link_renew' : 'signup_link', $partnerId, null, ($renew ? 'trocou' : 'criou') . ' o link de cadastro do parceiro', [], $partnerId);
        }
        return $t;
    }

    /** Parceiro dono do link, ou null se o link não existe mais. */
    public static function partnerForToken(PDO $pdo, string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) return null;
        $st = $pdo->prepare("SELECT w.id, w.name FROM partner_profiles p JOIN workspaces w ON w.id = p.partner_id WHERE p.signup_token = ? AND w.status = 'active'");
        $st->execute([$token]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ['id' => (int)$r['id'], 'name' => (string)$r['name']] : null;
    }

    /** Pedido de cadastro vindo do link público. */
    public static function submit(PDO $pdo, string $token, array $in): array
    {
        $partner = self::partnerForToken($pdo, $token);
        if (!$partner) throw new \DomainException('Este link de cadastro não vale mais. Peça um link novo para a upScale.');
        $name = mb_substr(trim(strip_tags((string)($in['name'] ?? ''))), 0, 120);
        $email = strtolower(trim((string)($in['email'] ?? '')));
        $phone = preg_replace('/\D+/', '', (string)($in['phone'] ?? ''));
        $password = (string)($in['password'] ?? '');
        if (mb_strlen($name) < 3) throw new \InvalidArgumentException('Informe seu nome completo.');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Informe um e-mail válido.');
        if (strlen($phone) < 10 || strlen($phone) > 13) throw new \InvalidArgumentException('Informe o WhatsApp com DDD.');
        if (strlen($password) < 8) throw new \InvalidArgumentException('A senha precisa ter pelo menos 8 caracteres.');

        // Já tem acesso a este parceiro? Não precisa de pedido.
        $u = (new UserRepository($pdo))->findByEmail($email);
        if ($u) {
            $st = $pdo->prepare('SELECT 1 FROM workspace_memberships WHERE workspace_id = ? AND user_id = ?');
            $st->execute([$partner['id'], (int)$u['id']]);
            if ($st->fetchColumn()) throw new \DomainException('Este e-mail já tem acesso. Entre pela tela de login.');
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $now = Ledger::now();
        $st = $pdo->prepare("SELECT id FROM partner_signups WHERE partner_id = ? AND email = ? AND status = 'pending'");
        $st->execute([$partner['id'], $email]);
        $id = (int)$st->fetchColumn();
        if ($id) {
            $pdo->prepare('UPDATE partner_signups SET name = ?, phone = ?, password_hash = ?, created_at = ? WHERE id = ?')->execute([$name, $phone, $hash, $now, $id]);
        } else {
            $pdo->prepare("INSERT INTO partner_signups (partner_id, name, email, phone, password_hash, status, created_at) VALUES (?, ?, ?, ?, ?, 'pending', ?)")
                ->execute([$partner['id'], $name, $email, $phone, $hash, $now]);
            $id = (int)$pdo->lastInsertId();
        }
        Audit::log($pdo, 'access', 'signup', $partner['id'], $email, $name . ' (' . $email . ') pediu acesso ao painel do parceiro', [], $partner['id']);
        return ['id' => $id, 'partner' => $partner['name']];
    }

    /** Pedidos aguardando (para a tela do parceiro em Parceiros). */
    public static function pending(PDO $pdo, int $partnerId): array
    {
        $st = $pdo->prepare("SELECT id, name, email, phone, created_at FROM partner_signups WHERE partner_id = ? AND status = 'pending' ORDER BY id DESC");
        $st->execute([$partnerId]);
        return array_map(fn($r) => ['id' => (int)$r['id']] + $r, $st->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function pendingCount(PDO $pdo): int
    {
        try {
            return (int)$pdo->query("SELECT COUNT(*) FROM partner_signups WHERE status = 'pending'")->fetchColumn();
        } catch (\PDOException $e) {
            return 0;
        }
    }

    /** Aceita: cria (ou liga) o login com a senha que a própria pessoa escolheu. */
    public static function accept(PDO $pdo, int $partnerId, int $signupId, ?int $by = null): array
    {
        $s = self::row($pdo, $partnerId, $signupId);
        $users = new UserRepository($pdo);
        $u = $users->findByEmail($s['email']);
        if ($u) {
            // Login existente: só ganha acesso ao parceiro; a senha que ele já usa continua valendo.
            $uid = (int)$u['id'];
            $st = $pdo->prepare('SELECT 1 FROM workspace_memberships WHERE workspace_id = ? AND user_id = ?');
            $st->execute([$partnerId, $uid]);
            if (!$st->fetchColumn()) {
                $pdo->prepare('INSERT INTO workspace_memberships (workspace_id, user_id, role) VALUES (?, ?, ?)')->execute([$partnerId, $uid, 'partner_admin']);
            }
            $msg = 'Acesso liberado. Esse e-mail já tinha login, então ele entra com a senha que já usa.';
        } else {
            $uid = (int)$users->upsertForWorkspace($partnerId, 'partner_admin', $s['email'], null, $s['name'])['user_id'];
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$s['password_hash'], $uid]);
            if (!empty($s['phone'])) {
                try { $pdo->prepare("UPDATE users SET phone = ? WHERE id = ? AND (phone IS NULL OR phone = '')")->execute([$s['phone'], $uid]); } catch (\PDOException $e) {}
            }
            $msg = 'Acesso liberado. ' . $s['name'] . ' já pode entrar com o e-mail e a senha que cadastrou.';
        }
        $pdo->prepare("UPDATE partner_signups SET status = 'accepted', decided_at = ?, decided_by = ?, user_id = ?, password_hash = '' WHERE id = ?")
            ->execute([Ledger::now(), $by, $uid, $signupId]);
        Audit::log($pdo, 'access', 'signup_accept', $partnerId, $s['email'], 'aceitou o cadastro de ' . $s['email'] . ' no painel do parceiro', [], $partnerId);
        return ['user_id' => $uid, 'message' => $msg];
    }

    public static function reject(PDO $pdo, int $partnerId, int $signupId, ?int $by = null): void
    {
        $s = self::row($pdo, $partnerId, $signupId);
        $pdo->prepare("UPDATE partner_signups SET status = 'rejected', decided_at = ?, decided_by = ?, password_hash = '' WHERE id = ?")->execute([Ledger::now(), $by, $signupId]);
        Audit::log($pdo, 'access', 'signup_reject', $partnerId, $s['email'], 'recusou o cadastro de ' . $s['email'], [], $partnerId);
    }

    private static function row(PDO $pdo, int $partnerId, int $signupId): array
    {
        $st = $pdo->prepare("SELECT * FROM partner_signups WHERE id = ? AND partner_id = ? AND status = 'pending'");
        $st->execute([$signupId, $partnerId]);
        $s = $st->fetch(PDO::FETCH_ASSOC);
        if (!$s) throw new \DomainException('Pedido de cadastro não encontrado ou já decidido.');
        return $s;
    }
}
