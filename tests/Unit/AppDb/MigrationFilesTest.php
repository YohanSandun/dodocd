<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit\AppDb;

use Dodo\AppDb\MigrationException;
use Dodo\AppDb\MigrationLog;
use Dodo\AppDb\MigrationRunner;
use Dodo\AppDb\SqlSplitter;
use Dodo\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The parts of app migrations that don't need a MySQL server: finding the files and DodoCD's own log. */
final class MigrationFilesTest extends TestCase
{
    private string $release;

    protected function setUp(): void
    {
        $this->release = $this->tempDir();
    }

    private function migrations(array $files): void
    {
        $this->writeFiles($this->release . '/' . MigrationRunner::DIR, $files);
    }

    public function testNoMigrationsFolderMeansNoMigrations(): void
    {
        $this->assertSame([], MigrationRunner::files($this->release));
    }

    public function testListsFilesInByteOrderWithChecksums(): void
    {
        $this->migrations(['2024_02_b.sql' => 'SELECT 2;', '2024_01_a.sql' => 'SELECT 1;', '10_x.sql' => 'x', 'B.sql' => 'b', 'a.sql' => 'a']);

        $files = MigrationRunner::files($this->release);

        $this->assertSame(['10_x.sql', '2024_01_a.sql', '2024_02_b.sql', 'B.sql', 'a.sql'], array_keys($files));
        $this->assertSame($this->release . '/' . MigrationRunner::DIR . '/2024_01_a.sql', $files['2024_01_a.sql']['path']);
        $this->assertSame(hash('sha256', 'SELECT 1;'), $files['2024_01_a.sql']['checksum']);
    }

    public function testChecksumIgnoresLineEndingsAndBom(): void
    {
        $this->migrations(['a.sql' => "SELECT 1;\nSELECT 2;\n", 'b.sql' => "\xEF\xBB\xBFSELECT 1;\r\nSELECT 2;\r\n"]);

        $files = MigrationRunner::files($this->release);

        $this->assertSame($files['a.sql']['checksum'], $files['b.sql']['checksum']);
        $this->assertSame(hash('sha256', SqlSplitter::normalize("SELECT 1;\nSELECT 2;\n")), $files['a.sql']['checksum']);
    }

    public static function invalidNames(): array
    {
        return [
            'not sql' => ['README.md'],
            'space in name' => ['001 init.sql'],
            'uppercase extension' => ['001.SQL'],
        ];
    }

    #[DataProvider('invalidNames')]
    public function testRejectsFilesThatAreNotMigrations(string $name): void
    {
        $this->migrations(['001_ok.sql' => 'SELECT 1;', $name => 'x']);

        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage("\"" . MigrationRunner::DIR . "/{$name}\" is not a valid migration");

        MigrationRunner::files($this->release);
    }

    public function testRejectsFolders(): void
    {
        mkdir($this->release . '/' . MigrationRunner::DIR . '/nested.sql', 0777, true);

        $this->expectException(MigrationException::class);

        MigrationRunner::files($this->release);
    }

    public function testMigrationExceptionCarriesStatusAndProgress(): void
    {
        $e = new MigrationException('failed', 409, 3);

        $this->assertSame([409, 3], [$e->status, $e->statementsRun]);
        $this->assertSame([422, 0], [(new MigrationException('x'))->status, (new MigrationException('x'))->statementsRun]);
    }

    public function testLogRecordsResultsPerDeployment(): void
    {
        $pdo = $this->database();
        $siteId = $this->insertSite($pdo);
        $pdo->exec("INSERT INTO deployments (site_id, status, started_at) VALUES ({$siteId}, 'running', '2026-01-01 00:00:00')");
        $deploymentId = (int) $pdo->lastInsertId();
        $result = ['name' => '001.sql', 'checksum' => str_repeat('a', 64), 'status' => 'failed',
            'statements_run' => 2, 'statements_total' => 5, 'duration_ms' => 40, 'error' => 'Syntax error'];

        MigrationLog::record($pdo, $siteId, $deploymentId, null, null, $result);
        MigrationLog::record($pdo, $siteId, null, null, null, ['name' => '002.sql', 'status' => 'baseline', 'error' => null] + $result);

        $this->assertSame([[
            'name' => '001.sql', 'status' => 'failed', 'statements_run' => 2, 'statements_total' => 5,
            'duration_ms' => 40, 'error' => 'Syntax error',
        ]], MigrationLog::forDeployment($pdo, $deploymentId));
        $this->assertSame(['002.sql', '001.sql'], array_column(MigrationLog::recent($pdo, $siteId), 'name'));
        $this->assertSame(['002.sql'], array_column(MigrationLog::recent($pdo, $siteId, 1), 'name'));
    }

    public function testDriftComparesARelease(): void
    {
        $pdo = $this->database();
        $siteId = $this->insertSite($pdo);
        $result = ['checksum' => str_repeat('a', 64), 'statements_run' => 1, 'statements_total' => 1, 'duration_ms' => 1, 'error' => null];
        foreach (['000_old.sql' => 'applied', '001.sql' => 'baseline', '003.sql' => 'failed'] as $name => $status) {
            MigrationLog::record($pdo, $siteId, null, null, null, ['name' => $name, 'status' => $status] + $result);
        }
        $this->migrations(['001.sql' => 'x', '002.sql' => 'x', '003.sql' => 'x']);

        $this->assertSame(
            ['stay_applied' => ['000_old.sql'], 'not_applied' => ['002.sql', '003.sql']],
            MigrationLog::drift($pdo, $siteId, $this->release),
        );
    }
}
