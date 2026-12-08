<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit\Deploy;

use Dodo\Deploy\Archive;
use Dodo\Deploy\DeployException;
use Dodo\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ZipArchive;

final class ArchiveTest extends TestCase
{
    private string $dir;
    private string $destination;

    protected function setUp(): void
    {
        $this->dir = $this->tempDir();
        $this->destination = $this->dir . '/release';
    }

    /** @param array<string, string> $entries Entry name => contents; names ending in "/" are folders. */
    private function zip(array $entries, ?callable $configure = null): string
    {
        $file = $this->dir . '/upload-' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new ZipArchive();
        $zip->open($file, ZipArchive::CREATE);
        foreach ($entries as $name => $contents) {
            str_ends_with($name, '/') ? $zip->addEmptyDir(rtrim($name, '/')) : $zip->addFromString($name, $contents);
        }
        if ($configure !== null) {
            $configure($zip);
        }
        $zip->close();

        return $file;
    }

    public function testExtractsAValidArchiveAndCountsFiles(): void
    {
        $zip = $this->zip(['index.php' => '<?php echo 1;', 'assets/' => '', 'assets/app.css' => 'body{}', '.htaccess' => 'x']);

        $this->assertSame(3, Archive::extract($zip, $this->destination));
        $this->assertSame('<?php echo 1;', file_get_contents("{$this->destination}/index.php"));
        $this->assertFileExists("{$this->destination}/assets/app.css");
        $this->assertFileExists("{$this->destination}/.htaccess");
    }

    public function testRejectsFilesThatAreNotZips(): void
    {
        $file = $this->dir . '/upload.zip';
        file_put_contents($file, 'definitely not a zip');

        $this->expectException(DeployException::class);
        $this->expectExceptionMessage('not a valid zip archive');

        Archive::extract($file, $this->destination);
    }

    public function testRejectsEmptyArchives(): void
    {
        $file = $this->dir . '/empty.zip';
        file_put_contents($file, "PK\x05\x06" . str_repeat("\0", 18)); // just an end-of-central-directory record

        $this->expectException(DeployException::class);
        $this->expectExceptionMessage('The archive is empty.');

        Archive::extract($file, $this->destination);
    }

    public static function unsafeNames(): array
    {
        return [
            'parent folder' => ['../evil.php', 'points outside the archive'],
            'parent folder further down' => ['a/../../evil.php', 'points outside the archive'],
            'absolute Unix path' => ['/etc/evil.php', 'has an absolute path'],
            'absolute Windows path' => ['C:/evil.php', 'has an absolute path'],
            'backslashes' => ['dir\\evil.php', 'uses backslashes'],
        ];
    }

    /** "Zip slip": a crafted entry name must never be written outside the release folder. */
    #[DataProvider('unsafeNames')]
    public function testRejectsEntriesThatCouldEscapeTheFolder(string $name, string $message): void
    {
        $zip = $this->zip(['ok.txt' => 'fine', $name => 'evil']);

        try {
            Archive::extract($zip, $this->destination);
            $this->fail('The archive should have been rejected.');
        } catch (DeployException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->destination, 'Nothing is extracted from a rejected archive.');
    }

    public function testRejectsSymlinks(): void
    {
        $zip = $this->zip(['link' => '/etc/passwd'], function (ZipArchive $zip): void {
            $zip->setExternalAttributesName('link', ZipArchive::OPSYS_UNIX, 0120777 << 16);
        });

        $this->expectException(DeployException::class);
        $this->expectExceptionMessage('symlink (link)');

        Archive::extract($zip, $this->destination);
    }

    public function testAllowsRegularUnixFilePermissions(): void
    {
        $zip = $this->zip(['run.sh' => '#!/bin/sh'], function (ZipArchive $zip): void {
            $zip->setExternalAttributesName('run.sh', ZipArchive::OPSYS_UNIX, 0100755 << 16);
        });

        $this->assertSame(1, Archive::extract($zip, $this->destination));
    }

    public function testDeployExceptionDefaultsToUnprocessableEntity(): void
    {
        $this->assertSame(422, (new DeployException('x'))->status);
        $this->assertSame(409, (new DeployException('x', 409))->status);
    }
}
