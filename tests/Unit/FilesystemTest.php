<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit;

use Dodo\Filesystem;
use Dodo\Tests\TestCase;

final class FilesystemTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->tempDir();
        $this->writeFiles($this->dir, [
            'index.php' => '<?php',
            'sub/b.txt' => 'b',
            'sub/deeper/c.txt' => 'c',
            '.htaccess' => 'Deny from all',
        ]);
        mkdir("{$this->dir}/empty");
    }

    public function testFilesListsEveryFileRelativeAndSorted(): void
    {
        $this->assertSame(['.htaccess', 'index.php', 'sub/b.txt', 'sub/deeper/c.txt'], Filesystem::files($this->dir));
    }

    public function testDirectoriesListsEveryFolderRelativeAndSorted(): void
    {
        $this->assertSame(['empty', 'sub', 'sub/deeper'], Filesystem::directories($this->dir));
    }

    public function testDeleteDirectoryRemovesEverything(): void
    {
        $dir = $this->tempDir();
        $this->writeFiles($dir, ['a/b/c.txt' => 'x', 'd.txt' => 'y']);

        Filesystem::deleteDirectory($dir);

        $this->assertDirectoryDoesNotExist($dir);
    }

    public function testDeleteDirectoryIgnoresMissingFolders(): void
    {
        Filesystem::deleteDirectory($this->dir . '/does-not-exist');

        $this->assertDirectoryExists($this->dir);
    }
}
