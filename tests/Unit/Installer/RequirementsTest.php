<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit\Installer;

use Dodo\Installer\Requirements;
use Dodo\Tests\TestCase;

final class RequirementsTest extends TestCase
{
    public function testChecksHaveALabelStatusAndDetail(): void
    {
        $checks = Requirements::check();

        $this->assertNotEmpty($checks);
        foreach ($checks as $check) {
            $this->assertSame(['label', 'status', 'detail'], array_keys($check));
            $this->assertContains($check['status'], ['ok', 'warn', 'fail']);
        }
    }

    public function testThisPhpMeetsTheHardRequirements(): void
    {
        $labels = ['PHP ' . Requirements::MIN_PHP . ' or newer', 'PDO SQLite extension', 'Zip extension', 'JSON extension'];

        foreach (Requirements::check() as $check) {
            if (in_array($check['label'], $labels, true)) {
                $this->assertSame('ok', $check['status'], $check['label']);
            }
        }
    }

    public function testOnlyFailuresBlockTheInstall(): void
    {
        $this->assertTrue(Requirements::passes([]));
        $this->assertTrue(Requirements::passes([['status' => 'ok'], ['status' => 'warn']]));
        $this->assertFalse(Requirements::passes([['status' => 'ok'], ['status' => 'fail']]));
    }

    public function testSqliteVersion(): void
    {
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+/', Requirements::sqliteVersion());
        $this->assertTrue(version_compare(Requirements::sqliteVersion(), Requirements::MIN_SQLITE, '>='));
    }

    public function testCapabilities(): void
    {
        $capabilities = Requirements::capabilities();

        $this->assertSame(PHP_VERSION, $capabilities['php_version']);
        $this->assertSame(Requirements::sqliteVersion(), $capabilities['sqlite_version']);
        $this->assertSame(extension_loaded('pdo_mysql'), $capabilities['pdo_mysql']);
    }
}
