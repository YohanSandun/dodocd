<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit\Deploy;

use Dodo\Deploy\Sync;
use Dodo\Filesystem;
use Dodo\Tests\TestCase;
use RuntimeException;

final class SyncTest extends TestCase
{
    private string $target;
    private string $previous;
    private string $source;
    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->target = $this->tempDir();
        $this->previous = $this->tempDir();
        $this->source = $this->tempDir();
        $this->log = [];
    }

    /** @param list<string> $excluded */
    private function sync(array $excluded = []): Sync
    {
        return new Sync($this->target, $excluded, function (string $line): void {
            $this->log[] = $line;
        });
    }

    public function testFirstDeployCopiesEverythingAndDeletesNothing(): void
    {
        $this->writeFiles($this->target, ['.env' => 'SECRET=1', 'index.php' => 'old']);
        $this->writeFiles($this->source, ['index.php' => 'new', 'assets/app.css' => 'css']);

        $sync = $this->sync();
        $sync->run($this->source, null);

        $this->assertSame('new', file_get_contents("{$this->target}/index.php"));
        $this->assertSame('css', file_get_contents("{$this->target}/assets/app.css"));
        $this->assertSame('SECRET=1', file_get_contents("{$this->target}/.env"));
        $this->assertSame(['added' => 1, 'updated' => 1, 'unchanged' => 0, 'deleted' => 0, 'skipped' => 0], $sync->stats);
    }

    public function testDeletesOnlyFilesFromThePreviousRelease(): void
    {
        $old = ['index.php' => 'v1', 'old.php' => 'gone', 'lib/old/helper.php' => 'gone', 'same.txt' => 'same'];
        $this->writeFiles($this->previous, $old);
        $this->writeFiles($this->target, $old + ['.env' => 'SECRET=1', 'uploads/photo.jpg' => 'jpg']);
        $this->writeFiles($this->source, ['index.php' => 'v2', 'new.php' => 'new', 'same.txt' => 'same']);

        $sync = $this->sync();
        $sync->run($this->source, $this->previous);

        $this->assertSame(['.env', 'index.php', 'new.php', 'same.txt', 'uploads/photo.jpg'], Filesystem::files($this->target));
        $this->assertSame('v2', file_get_contents("{$this->target}/index.php"));
        $this->assertDirectoryDoesNotExist("{$this->target}/lib", 'Folders the old release created are removed once empty.');
        $this->assertSame(['added' => 1, 'updated' => 1, 'unchanged' => 1, 'deleted' => 2, 'skipped' => 0], $sync->stats);
    }

    public function testKeepsOldFoldersThatStillHoldOtherFiles(): void
    {
        $this->writeFiles($this->previous, ['cache/build.txt' => 'x']);
        $this->writeFiles($this->target, ['cache/build.txt' => 'x', 'cache/runtime.txt' => 'user data']);
        $this->writeFiles($this->source, ['index.php' => 'v2']);

        $this->sync()->run($this->source, $this->previous);

        $this->assertFileDoesNotExist("{$this->target}/cache/build.txt");
        $this->assertFileExists("{$this->target}/cache/runtime.txt");
    }

    public function testNeverTouchesExcludedPaths(): void
    {
        $this->writeFiles($this->previous, ['dodocd/old.php' => 'x', 'index.php' => 'v1']);
        $this->writeFiles($this->target, ['dodocd/old.php' => 'dodocd itself', 'dodocd/agent/x.php' => 'x', 'index.php' => 'v1']);
        $this->writeFiles($this->source, ['dodocd/agent/x.php' => 'overwritten?', 'dodocd/new.php' => 'x', 'index.php' => 'v2']);

        $sync = $this->sync(['dodocd']);
        $sync->run($this->source, $this->previous);

        $this->assertSame('dodocd itself', file_get_contents("{$this->target}/dodocd/old.php"));
        $this->assertSame('x', file_get_contents("{$this->target}/dodocd/agent/x.php"));
        $this->assertFileDoesNotExist("{$this->target}/dodocd/new.php");
        $this->assertSame(2, $sync->stats['skipped']);
        $this->assertSame(['Skipped 2 files inside protected paths (dodocd).'], $this->log);
    }

    public function testReleaseOnlyFolderIsNotCopied(): void
    {
        $this->writeFiles($this->source, ['.dodocd/migrations/001.sql' => 'SELECT 1;', 'index.php' => 'x']);

        $this->sync()->run($this->source, null);

        $this->assertSame(['index.php'], Filesystem::files($this->target));
    }

    public function testRemovesReleaseOnlyCopiesLeftByOlderReleases(): void
    {
        $this->writeFiles($this->previous, ['.dodocd/migrations/001.sql' => 'x']);
        $this->writeFiles($this->target, ['.dodocd/migrations/001.sql' => 'x']);
        $this->writeFiles($this->source, ['.dodocd/migrations/001.sql' => 'x', 'index.php' => 'x']);

        $this->sync()->run($this->source, $this->previous);

        $this->assertSame(['index.php'], Filesystem::files($this->target));
    }

    public function testRunWithFileListDeletesListedFilesAndTheirEmptyFolders(): void
    {
        $this->writeFiles($this->target, ['agent/old/Gone.php' => 'x', 'agent/Kept.php' => 'v1', 'agent/config.php' => 'install state']);
        $this->writeFiles($this->source, ['agent/Kept.php' => 'v2']);

        $sync = $this->sync();
        $sync->runWithFileList($this->source, ['agent/old/Gone.php', 'agent/Kept.php']);

        $this->assertSame(['agent/Kept.php', 'agent/config.php'], Filesystem::files($this->target));
        $this->assertDirectoryDoesNotExist("{$this->target}/agent/old");
        $this->assertSame(1, $sync->stats['deleted']);
    }

    public function testRunWithoutFileListDeletesNothing(): void
    {
        $this->writeFiles($this->target, ['stray.php' => 'x']);
        $this->writeFiles($this->source, ['index.php' => 'x']);

        $this->sync()->runWithFileList($this->source, null);

        $this->assertFileExists("{$this->target}/stray.php");
    }

    public function testLeavesNoTempFilesBehind(): void
    {
        $this->writeFiles($this->target, ['a.txt' => 'old']);
        $this->writeFiles($this->source, ['a.txt' => 'new', 'b/c.txt' => 'new']);

        $this->sync()->run($this->source, null);

        $this->assertSame(['a.txt', 'b/c.txt'], Filesystem::files($this->target));
    }

    public function testRefusesToReplaceAFolderWithAFile(): void
    {
        mkdir("{$this->target}/config");
        $this->writeFiles($this->source, ['config' => 'a file now']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('a folder with that name exists');

        $this->sync()->run($this->source, null);
    }
}
