<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit\Db;

use Dodo\Db\Migrator;
use Dodo\Db\Sqlite;
use Dodo\Tests\TestCase;
use PDO;
use RuntimeException;

final class MigratorTest extends TestCase
{
    private function tables(PDO $pdo): array
    {
        return $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testAppliesDodocdsOwnSchemaOnce(): void
    {
        $pdo = Sqlite::open(':memory:');
        $migrator = new Migrator($pdo, DODO_AGENT . '/migrations');

        $ran = $migrator->migrate();

        $expected = array_map(fn (string $file) => basename($file, '.php'), glob(DODO_AGENT . '/migrations/*.php'));
        sort($expected);
        $this->assertSame($expected, $ran);
        $this->assertSame([], $migrator->migrate(), 'A second run has nothing left to apply.');

        foreach (['users', 'sites', 'site_databases', 'api_tokens', 'settings', 'audit_log', 'releases', 'deployments',
                     'login_attempts', 'app_migrations', 'dodo_migrations'] as $table) {
            $this->assertContains($table, $this->tables($pdo));
        }
    }

    public function testRunsMigrationsInNameOrder(): void
    {
        $dir = $this->tempDir();
        $this->writeFiles($dir, [
            '0002_second.php' => '<?php return function (PDO $pdo) { $pdo->exec("INSERT INTO log VALUES (\'second\')"); };',
            '0001_first.php' => '<?php return function (PDO $pdo) { $pdo->exec("CREATE TABLE log (name TEXT)"); $pdo->exec("INSERT INTO log VALUES (\'first\')"); };',
        ]);
        $pdo = Sqlite::open(':memory:');

        $this->assertSame(['0001_first', '0002_second'], (new Migrator($pdo, $dir))->migrate());
        $this->assertSame(['first', 'second'], $pdo->query('SELECT name FROM log')->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testAFailingMigrationIsRolledBackAndNotRecorded(): void
    {
        $dir = $this->tempDir();
        $this->writeFiles($dir, [
            '0001_ok.php' => '<?php return function (PDO $pdo) { $pdo->exec("CREATE TABLE ok (id INTEGER)"); };',
            '0002_broken.php' => '<?php return function (PDO $pdo) { $pdo->exec("CREATE TABLE half (id INTEGER)"); throw new RuntimeException("boom"); };',
            '0003_later.php' => '<?php return function (PDO $pdo) { $pdo->exec("CREATE TABLE later (id INTEGER)"); };',
        ]);
        $pdo = Sqlite::open(':memory:');

        try {
            (new Migrator($pdo, $dir))->migrate();
            $this->fail('The failing migration should have thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame(['dodo_migrations', 'ok'], $this->tables($pdo));
        $this->assertSame(['0001_ok'], $pdo->query('SELECT name FROM dodo_migrations')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertFalse($pdo->inTransaction());
    }

    public function testSqlitePathAndConnectionSettings(): void
    {
        $this->assertSame('/data/dodo.sqlite', Sqlite::path('/data/'));
        $this->assertSame('/data/dodo.sqlite', Sqlite::path('/data'));

        $pdo = Sqlite::open(':memory:');
        $this->assertSame(1, (int) $pdo->query('PRAGMA foreign_keys')->fetchColumn());
        $this->assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));
    }
}
