<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit;

use Dodo\Path;
use Dodo\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class PathTest extends TestCase
{
    public static function normalizeCases(): array
    {
        return [
            'already normal' => ['/var/www', '/var/www'],
            'trailing slash' => ['/var/www/', '/var/www'],
            'double slashes' => ['/var//www///html', '/var/www/html'],
            'dot segments' => ['/var/./www/.', '/var/www'],
            'dot-dot segments' => ['/var/www/../log/./x/..', '/var/log'],
            'dot-dot above root' => ['/../../etc', '/etc'],
            'relative becomes rooted' => ['a/b', '/a/b'],
            'empty' => ['', '/'],
            'backslashes' => ['C:\\xampp\\htdocs\\', 'C:/xampp/htdocs'],
            'lowercase drive' => ['c:/xampp/htdocs', 'C:/xampp/htdocs'],
            'drive root' => ['D:\\', 'D:/'],
            'drive with dot-dot' => ['D:\\a\\..\\..\\b', 'D:/b'],
        ];
    }

    #[DataProvider('normalizeCases')]
    public function testNormalize(string $path, string $expected): void
    {
        $this->assertSame($expected, Path::normalize($path));
    }

    public static function absoluteCases(): array
    {
        return [
            ['/var/www', true],
            ['\\server\\share', true],
            ['C:\\xampp', true],
            ['c:/xampp', true],
            ['C:xampp', false],
            ['var/www', false],
            ['./www', false],
            ['../www', false],
            ['', false],
        ];
    }

    #[DataProvider('absoluteCases')]
    public function testIsAbsolute(string $path, bool $expected): void
    {
        $this->assertSame($expected, Path::isAbsolute($path));
    }

    public static function withinCases(): array
    {
        return [
            'same folder' => ['/var/www', '/var/www', true],
            'child' => ['/var/www/site/index.php', '/var/www', true],
            'parent with trailing slash' => ['/var/www/site', '/var/www/', true],
            'sibling sharing a prefix' => ['/var/www-old', '/var/www', false],
            'parent of the folder' => ['/var', '/var/www', false],
            'escapes with dot-dot' => ['/var/www/../../etc', '/var/www', false],
            'stays inside with dot-dot' => ['/var/www/a/../b', '/var/www', true],
            'everything is within the root' => ['/etc/passwd', '/', true],
            'Windows paths' => ['C:\\xampp\\htdocs\\site', 'C:/xampp/htdocs', true],
            'other drive' => ['D:/xampp/htdocs', 'C:/xampp/htdocs', false],
        ];
    }

    #[DataProvider('withinCases')]
    public function testIsWithin(string $path, string $parent, bool $expected): void
    {
        $this->assertSame($expected, Path::isWithin($path, $parent));
    }

    public function testIsWithinIgnoresCaseOnlyOnWindows(): void
    {
        $this->assertSame(DIRECTORY_SEPARATOR === '\\', Path::isWithin('/Var/WWW/site', '/var/www'));
    }

    public function testRelative(): void
    {
        $this->assertSame('site/index.php', Path::relative('/var/www/site/index.php', '/var/www'));
        $this->assertSame('site', Path::relative('C:\\xampp\\htdocs\\site', 'C:/xampp/htdocs/'));
        $this->assertSame('', Path::relative('/var/www', '/var/www'));
    }

    public function testCanonicalResolvesExistingPaths(): void
    {
        $dir = $this->tempDir();
        mkdir("{$dir}/a");

        $this->assertSame($dir . '/a', Path::canonical("{$dir}/a/../a/./"));
    }

    public function testCanonicalNormalizesMissingPaths(): void
    {
        $dir = $this->tempDir();

        $this->assertSame($dir . '/missing/file', Path::canonical("{$dir}/missing/x/../file"));
    }

    public function testEverythingIsAllowedWithoutOpenBasedir(): void
    {
        if ((string) ini_get('open_basedir') !== '') {
            $this->markTestSkipped('open_basedir is set for this PHP.');
        }

        $this->assertTrue(Path::allowedByOpenBasedir('/anywhere/at/all'));
    }
}
