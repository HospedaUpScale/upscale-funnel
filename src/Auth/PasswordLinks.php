<?php

namespace App\Auth;

use PDO;
use RuntimeException;
use Throwable;

final class PasswordLinks
{
    public function __construct(private PDO $pdo) {}

    public function issue(string $email, bool $invite = false): bool
    {
        try {
            $host = getenv('SMTP_HOST') ?: 'smtp.hostinger.com';
            $from = getenv('SMTP_USER') ?: 'admin@upscalefunnel.site';
            $secret = getenv('SMTP_PASSWORD');
            $hub = getenv('HUB_URL') ?: 'https://upscalefunnel.site/hub/';
            if (!$secret || !filter_var($from, FILTER_VALIDATE_EMAIL) ||
                !filter_var($email, FILTER_VALIDATE_EMAIL) ||
                !preg_match('/\A[a-z0-9.-]+\z/i', $host) ||
                !filter_var($hub, FILTER_VALIDATE_URL) || parse_url($hub, PHP_URL_SCHEME) !== 'https' ||
                strpbrk($hub, '?#') !== false) {
                return false;
            }

            $token = bin2hex(random_bytes(32));
            $hash = hash('sha256', $token);
            $expires = time() + ($invite ? 86400 : 3600);
            $stmt = $this->pdo->prepare('UPDATE users SET password_link_hash = ?, password_link_expires = ? WHERE email = ?');
            $stmt->execute([$hash, $expires, $email]);
            if (!$stmt->rowCount()) {
                return false;
            }

            $link = $hub . \App\Security\LoginGate::inviteQuery() . '#definir-senha=' . $token;
            $subject = $invite ? 'Convite para o Upscale Funnel' : 'Redefina sua senha do Upscale Funnel';
            $message = "From: {$from}\r\nTo: {$email}\r\nSubject: {$subject}\r\n"
                . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
                . quoted_printable_encode("Abra o link para definir sua senha:\r\n{$link}\r\n\r\n"
                    . "Este link é de uso único. Se você não esperava este e-mail, ignore a mensagem.\r\n");
            $smtp = curl_init("smtps://{$host}:465");
            $offset = 0;
            curl_setopt_array($smtp, [
                CURLOPT_USERNAME => $from,
                CURLOPT_PASSWORD => $secret,
                CURLOPT_MAIL_FROM => $from,
                CURLOPT_MAIL_RCPT => [$email],
                CURLOPT_UPLOAD => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_READFUNCTION => static function ($handle, $stream, $length) use ($message, &$offset) {
                    $chunk = substr($message, $offset, $length);
                    $offset += strlen($chunk);
                    return $chunk;
                },
            ]);
            $sent = curl_exec($smtp) !== false;
            curl_close($smtp);
            if (!$sent) {
                throw new RuntimeException('SMTP delivery failed');
            }
            return true;
        } catch (Throwable $e) {
            error_log('Upscale password email delivery failed');
            return false;
        }
    }

    public function redeem(string $token, string $password): bool
    {
        $hash = hash('sha256', $token);
        $sessions = new AuthSessionRepository($this->pdo);
        $sessions->ensureSchema();
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('SELECT id FROM users WHERE password_link_hash = ? AND password_link_expires >= ?');
            $stmt->execute([$hash, time()]);
            $userId = (int) $stmt->fetchColumn();
            $stmt->closeCursor();
            if (!$userId) {
                $this->pdo->rollBack();
                return false;
            }
            $stmt = $this->pdo->prepare('UPDATE users SET password_hash = ?, password_link_hash = NULL, password_link_expires = NULL WHERE id = ? AND password_link_hash = ? AND password_link_expires >= ?');
            $stmt->execute([password_hash($password, PASSWORD_DEFAULT), $userId, $hash, time()]);
            if ($stmt->rowCount() !== 1) {
                $this->pdo->rollBack();
                return false;
            }
            $sessions->revokeForUser($userId);
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
