<?php

namespace Tests\Integration;

use App\Auth\AuthSessionRepository;
use App\Auth\PasswordLinks;
use App\Database\Migrator;
use PDO;
use Tests\TestCase;

class PasswordLinksTest extends TestCase
{
    public function testPasswordLinkExpiresAndCanOnlyBeUsedOnce(): void
    {
        $pdo = new PDO('sqlite::memory:');
        (new Migrator($pdo, 'sqlite', dirname(__DIR__, 2) . '/migrations'))->run();
        $token = bin2hex(random_bytes(32));
        $statement = $pdo->prepare('INSERT INTO users (name, email, password_hash, password_link_hash, password_link_expires) VALUES (?, ?, ?, ?, ?)');
        $statement->execute(['Conta teste', 'teste@example.com', password_hash('senha-antiga', PASSWORD_DEFAULT), hash('sha256', $token), time() - 60]);
        $userId = (int) $pdo->lastInsertId();
        $session = (new AuthSessionRepository($pdo))->create($userId, 0, 'super_admin');
        $links = new PasswordLinks($pdo);
        $this->assertFalse($links->redeem($token, 'senha-nova-testada'));
        $pdo->exec('UPDATE users SET password_link_expires = ' . (time() + 60));
        $this->assertTrue($links->redeem($token, 'senha-nova-testada'));
        $this->assertFalse($links->redeem($token, 'senha-reutilizada'));
        $this->assertTrue(password_verify('senha-nova-testada', $pdo->query('SELECT password_hash FROM users')->fetchColumn()));
        $this->assertEquals(null, (new AuthSessionRepository($pdo))->find($session['token']));
    }
}
