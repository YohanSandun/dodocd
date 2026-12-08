<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit\Update;

use Dodo\Tests\TestCase;
use Dodo\Update\Package;
use Dodo\Update\UpdateException;
use PHPUnit\Framework\Attributes\DataProvider;

final class PackageTest extends TestCase
{
    private const FILES = [
        'index.php' => '<?php require "agent/bootstrap.php";',
        'agent/bootstrap.php' => '<?php // bootstrap',
        'agent/src/Thing.php' => '<?php // thing',
    ];

    private string $extracted;

    protected function setUp(): void
    {
        $this->extracted = $this->tempDir();
    }

    /** @param array<string, string> $files */
    private static function manifest(array $files, array $overrides = []): array
    {
        return $overrides + [
            'name' => 'dodocd',
            'version' => '99.0.0',
            'commit' => 'abc123',
            'built_at' => '2026-01-01 00:00:00',
            'requires' => [],
            'files' => array_map(fn (string $contents) => hash('sha256', $contents), $files),
        ];
    }

    /** Writes an extracted package: dodocd/ with the files and agent/manifest.json. */
    private function package(array $files = self::FILES, ?array $manifest = null): string
    {
        $dir = $this->extracted . '/' . Package::ROOT;
        $this->writeFiles($dir, $files);
        $this->writeFiles($dir, [Package::MANIFEST => json_encode($manifest ?? self::manifest($files))]);

        return $dir;
    }

    private function assertRejected(string $message): void
    {
        try {
            Package::load($this->extracted);
            $this->fail('The package should have been rejected.');
        } catch (UpdateException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testLoadsAValidUnsignedPackage(): void
    {
        $dir = $this->package();

        $package = Package::load($this->extracted);

        $this->assertSame($dir, $package->dir);
        $this->assertSame('99.0.0', $package->version());
        $this->assertSame('unsigned', $package->signature['status']);
        $this->assertFalse($package->signed());
        $this->assertSame([], $package->problems);
    }

    public function testRejectsAnythingButASingleDodocdFolder(): void
    {
        $this->writeFiles($this->extracted, ['dodocd-main/index.php' => 'x']);
        $this->assertRejected('This is not a DodoCD package');
    }

    public function testRejectsExtraTopLevelEntries(): void
    {
        $this->package();
        $this->writeFiles($this->extracted, ['README.md' => 'x']);

        $this->assertRejected('This is not a DodoCD package');
    }

    public function testRejectsAMissingManifest(): void
    {
        $this->writeFiles($this->extracted . '/dodocd', self::FILES);

        $this->assertRejected('has no valid agent/manifest.json');
    }

    public static function invalidManifests(): array
    {
        $hashes = array_map(fn (string $c) => hash('sha256', $c), self::FILES);

        return [
            'other name' => [['name' => 'other']],
            'version not semver' => [['version' => 'latest']],
            'version missing' => [['version' => null]],
            'no files' => [['files' => []]],
            'hash not sha256' => [['files' => ['index.php' => 'md5'] + $hashes]],
            'requires not a list' => [['requires' => 'php 8']],
        ];
    }

    #[DataProvider('invalidManifests')]
    public function testRejectsInvalidManifests(array $overrides): void
    {
        $this->package(self::FILES, self::manifest(self::FILES, $overrides));

        $this->assertRejected('has no valid agent/manifest.json');
    }

    public function testAcceptsPreReleaseVersions(): void
    {
        $this->package(self::FILES, self::manifest(self::FILES, ['version' => '99.0.0-beta.1']));

        $this->assertSame('99.0.0-beta.1', Package::load($this->extracted)->version());
    }

    public function testRejectsFilesTheManifestDoesNotList(): void
    {
        $dir = $this->package();
        $this->writeFiles($dir, ['agent/src/Backdoor.php' => '<?php evil();']);

        $this->assertRejected("contains agent/src/Backdoor.php, which its manifest doesn't list");
    }

    public function testRejectsModifiedFiles(): void
    {
        $dir = $this->package();
        file_put_contents("{$dir}/agent/src/Thing.php", '<?php // changed');

        $this->assertRejected("agent/src/Thing.php in the package doesn't match its manifest");
    }

    public function testRejectsIncompletePackages(): void
    {
        $dir = $this->package();
        unlink("{$dir}/index.php");

        $this->assertRejected('The package is incomplete. Missing: index.php.');
    }

    public function testRejectsInstallStateInsideAPackage(): void
    {
        $files = self::FILES + ['agent/config.php' => '<?php return [];'];
        $this->package($files);

        $this->assertRejected('agent/config.php, which belongs to an install');
    }

    public function testRejectsABadSignature(): void
    {
        $dir = $this->package();
        $this->writeFiles($dir, [Package::SIGNATURE => base64_encode(random_bytes(72))]);

        $this->assertRejected('The package signature does not match');
    }

    public function testReportsWhyThisServerCannotRunThePackage(): void
    {
        $this->package(self::FILES, self::manifest(self::FILES, [
            'version' => '0.0.1',
            'requires' => ['php' => '99.0.0', 'sqlite' => '99.0.0', 'extensions' => ['json', 'no_such_extension']],
        ]));

        $problems = Package::load($this->extracted)->problems;

        $this->assertCount(4, $problems);
        $this->assertStringContainsString('older than the running version ' . DODO_VERSION, $problems[0]);
        $this->assertStringContainsString('needs PHP 99.0.0', $problems[1]);
        $this->assertStringContainsString('needs SQLite 99.0.0', $problems[2]);
        $this->assertStringContainsString('needs the no_such_extension PHP extension', $problems[3]);
    }

    public function testReinstallingTheRunningVersionIsAllowed(): void
    {
        $this->package(self::FILES, self::manifest(self::FILES, ['version' => DODO_VERSION]));

        $this->assertSame([], Package::load($this->extracted)->problems);
    }

    public function testChangesComparesWithTheInstalledFiles(): void
    {
        $this->package();
        $package = Package::load($this->extracted);
        $root = $this->tempDir();
        $this->writeFiles($root, [
            'index.php' => self::FILES['index.php'],
            'agent/bootstrap.php' => '<?php // older',
            'agent/src/Removed.php' => '<?php // dropped in this version',
            'agent/src/Mine.php' => '<?php // never part of a package',
        ]);
        $installed = ['index.php' => 'x', 'agent/bootstrap.php' => 'x', 'agent/src/Removed.php' => 'x', 'agent/src/Gone.php' => 'x'];

        $this->assertSame([
            'added' => ['agent/src/Thing.php'],
            'changed' => ['agent/bootstrap.php'],
            'removed' => ['agent/src/Removed.php'],
            'unchanged' => 1,
        ], $package->changes($root, $installed));
        $this->assertSame([], $package->changes($root, null)['removed'], 'Without a manifest nothing is removed.');
    }

    public function testInstalledFilesReadsTheInstallsManifest(): void
    {
        $root = $this->tempDir();
        $this->assertNull(Package::installedFiles($root));

        $this->writeFiles($root, [Package::MANIFEST => json_encode(self::manifest(self::FILES))]);
        $this->assertSame(array_keys(self::FILES), array_keys(Package::installedFiles($root)));

        $this->writeFiles($root, [Package::MANIFEST => '{not json']);
        $this->assertNull(Package::installedFiles($root));
    }
}
