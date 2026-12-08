<?php

declare(strict_types=1);

namespace Dodo\Tests;

use Dodo\Db\Migrator;
use Dodo\Db\Sqlite;
use Dodo\Filesystem;
use Dodo\Path;
use PDO;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            Filesystem::deleteDirectory($dir);
        }
        $this->tempDirs = [];

        parent::tearDown();
    }

    /** A new empty folder, removed after the test. Resolved, so it compares equal to Path::canonical(). */
    protected function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/dodo-test-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $dir = Path::canonical($dir);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    /** @param array<string, string> $files Relative path => contents. */
    protected function writeFiles(string $dir, array $files): void
    {
        foreach ($files as $path => $contents) {
            $file = "{$dir}/{$path}";
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0777, true);
            }
            file_put_contents($file, $contents);
        }
    }

    /** An in-memory DodoCD database with every schema migration applied. */
    protected function database(): PDO
    {
        $pdo = Sqlite::open(':memory:');
        (new Migrator($pdo, DODO_AGENT . '/migrations'))->migrate();

        return $pdo;
    }

    /** @return int The new site's id. */
    protected function insertSite(PDO $pdo, string $slug = 'main-site', string $targetPath = '/var/www/site'): int
    {
        $pdo->prepare('INSERT INTO sites (slug, name, url, target_path, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$slug, ucfirst($slug), 'https://example.com', $targetPath, dodo_now(), dodo_now()]);

        return (int) $pdo->lastInsertId();
    }
}
