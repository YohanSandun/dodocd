<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit\Auth;

use Dodo\Auth\Login;
use Dodo\Tests\TestCase;
use PDO;

final class LoginTest extends TestCase
{
    private PDO $pdo;
    private Login $login;
    private int $userId;

    protected function setUp(): void
    {
        $this->pdo = $this->database();
        $this->login = new Login($this->pdo);
        $this->userId = $this->insertUser('admin@example.com', 'correct horse');
    }

    private function insertUser(string $email, string $password, array $options = []): int
    {
        $this->pdo->prepare('INSERT INTO users (name, email, password_hash, created_at) VALUES (?, ?, ?, ?)')
            ->execute(['Admin', $email, password_hash($password, PASSWORD_DEFAULT, $options), dodo_now()]);

        return (int) $this->pdo->lastInsertId();
    }

    private function attempts(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn();
    }

    public function testSignsInWithTheRightPassword(): void
    {
        $user = $this->login->attempt('admin@example.com', 'correct horse', '203.0.113.1');

        $this->assertSame($this->userId, (int) $user['id']);
        $this->assertNotNull($this->pdo->query('SELECT last_login_at FROM users')->fetchColumn());
        $audit = $this->pdo->query('SELECT user_id, action, details FROM audit_log')->fetch();
        $this->assertSame([$this->userId, 'login', '{"ip":"203.0.113.1"}'], [(int) $audit['user_id'], $audit['action'], $audit['details']]);
    }

    public function testEmailIsCaseInsensitive(): void
    {
        $this->assertNotNull($this->login->attempt('ADMIN@example.com', 'correct horse', '203.0.113.1'));
    }

    public function testRecordsFailures(): void
    {
        $this->assertNull($this->login->attempt('admin@example.com', 'wrong', '203.0.113.1'));
        $this->assertNull($this->login->attempt('nobody@example.com', 'correct horse', '203.0.113.1'));

        $this->assertSame(2, $this->attempts());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
    }

    public function testLocksOutAnAccountAfterRepeatedFailuresFromOneIp(): void
    {
        for ($i = 0; $i < Login::MAX_PER_ACCOUNT - 1; $i++) {
            $this->login->attempt('admin@example.com', 'wrong', '203.0.113.1');
        }
        $this->assertFalse($this->login->lockedOut('admin@example.com', '203.0.113.1'));

        $this->login->attempt('admin@example.com', 'wrong', '203.0.113.1');

        $this->assertTrue($this->login->lockedOut('admin@example.com', '203.0.113.1'));
        $this->assertTrue($this->login->lockedOut('Admin@Example.com', '203.0.113.1'));
        $this->assertFalse($this->login->lockedOut('admin@example.com', '198.51.100.7'), 'Other IPs can still sign in.');
        $this->assertFalse($this->login->lockedOut('other@example.com', '203.0.113.1'));
    }

    public function testLocksOutAnIpTryingManyAccounts(): void
    {
        for ($i = 0; $i < Login::MAX_PER_IP; $i++) {
            $this->login->attempt("user{$i}@example.com", 'guess', '203.0.113.1');
        }

        $this->assertTrue($this->login->lockedOut('fresh@example.com', '203.0.113.1'));
        $this->assertFalse($this->login->lockedOut('fresh@example.com', '198.51.100.7'));
    }

    public function testOldFailuresExpire(): void
    {
        $old = gmdate('Y-m-d H:i:s', time() - (Login::WINDOW_MINUTES + 1) * 60);
        $insert = $this->pdo->prepare('INSERT INTO login_attempts (email, ip, created_at) VALUES (?, ?, ?)');
        for ($i = 0; $i < Login::MAX_PER_IP; $i++) {
            $insert->execute(['admin@example.com', '203.0.113.1', $old]);
        }

        $this->assertFalse($this->login->lockedOut('admin@example.com', '203.0.113.1'));
    }

    public function testFailuresOlderThanADayArePurged(): void
    {
        $this->pdo->prepare('INSERT INTO login_attempts (email, ip, created_at) VALUES (?, ?, ?)')
            ->execute(['admin@example.com', '203.0.113.1', gmdate('Y-m-d H:i:s', time() - 2 * 86400)]);

        $this->login->attempt('admin@example.com', 'wrong', '203.0.113.1');

        $this->assertSame(1, $this->attempts());
    }

    public function testSuccessClearsTheAccountsFailures(): void
    {
        $this->login->attempt('admin@example.com', 'wrong', '203.0.113.1');
        $this->login->attempt('admin@example.com', 'wrong', '198.51.100.7');

        $this->login->attempt('admin@example.com', 'correct horse', '203.0.113.1');

        $this->assertSame(1, $this->attempts(), 'Only failures from the IP that signed in are cleared.');
    }

    public function testRehashesOutdatedPasswordHashes(): void
    {
        $userId = $this->insertUser('old@example.com', 'secret', ['cost' => 4]);

        $this->login->attempt('old@example.com', 'secret', '203.0.113.1');

        $hash = $this->pdo->query("SELECT password_hash FROM users WHERE id = {$userId}")->fetchColumn();
        $this->assertFalse(password_needs_rehash($hash, PASSWORD_DEFAULT));
        $this->assertTrue(password_verify('secret', $hash));
    }
}
