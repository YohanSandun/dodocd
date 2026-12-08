<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit;

use Dodo\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class HelpersTest extends TestCase
{
    private array $server;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        parent::tearDown();
    }

    public static function iniBytes(): array
    {
        return [
            ['64M', 64 * 1024 ** 2],
            ['64m', 64 * 1024 ** 2],
            ['2G', 2 * 1024 ** 3],
            ['512K', 512 * 1024],
            ['1048576', 1048576],
            [' 8M ', 8 * 1024 ** 2],
            ['0', 0],
            ['', 0],
        ];
    }

    #[DataProvider('iniBytes')]
    public function testIniBytes(string $value, int $expected): void
    {
        $this->assertSame($expected, dodo_ini_bytes($value));
    }

    public static function formattedBytes(): array
    {
        return [
            [0, '0 B'],
            [1023, '1023 B'],
            [1024, '1 KB'],
            [1536, '1.5 KB'],
            [5 * 1024 ** 2, '5 MB'],
            [1024 ** 3, '1 GB'],
            [(int) (2.25 * 1024 ** 3), '2.3 GB'],
        ];
    }

    #[DataProvider('formattedBytes')]
    public function testFormatBytes(int $bytes, string $expected): void
    {
        $this->assertSame($expected, dodo_format_bytes($bytes));
    }

    public function testNowIsUtcInStorageFormat(): void
    {
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', dodo_now());
        $this->assertEqualsWithDelta(time(), strtotime(dodo_now() . ' UTC'), 2);
    }

    public function testDuration(): void
    {
        $this->assertSame('42s', dodo_duration('2024-01-01 00:00:00', '2024-01-01 00:00:42'));
        $this->assertSame('1m 05s', dodo_duration('2024-01-01 00:00:00', '2024-01-01 00:01:05'));
        $this->assertSame('61m 00s', dodo_duration('2024-01-01 00:00:00', '2024-01-01 01:01:00'));
        $this->assertSame('0s', dodo_duration('2024-01-01 00:00:10', '2024-01-01 00:00:00'));
        $this->assertSame('—', dodo_duration('2024-01-01 00:00:00', null));
    }

    public function testTime(): void
    {
        $this->assertSame('—', dodo_time(null));
        $this->assertSame(
            '<time datetime="2024-01-02T03:04:05Z" title="2024-01-02 03:04:05 UTC">2024-01-02 03:04 UTC</time>',
            dodo_time('2024-01-02 03:04:05'),
        );
    }

    public function testEscape(): void
    {
        $this->assertSame('&lt;a href=&quot;x&quot;&gt;it&#039;s&lt;/a&gt;', e('<a href="x">it\'s</a>'));
        $this->assertSame('42', e(42));
        $this->assertSame('', e(null));
    }

    public function testStatusBadge(): void
    {
        $this->assertSame('<span class="badge ok">Success</span>', dodo_status_badge('success'));
        $this->assertSame('<span class="badge fail">Failed</span>', dodo_status_badge('failed'));
        $this->assertSame('<span class="badge warn">Running</span>', dodo_status_badge('running'));
        $this->assertSame('<span class="badge warn">&lt;b&gt;</span>', dodo_status_badge('<b>'));
    }

    public function testMigrationBadge(): void
    {
        $this->assertSame('<span class="badge ok">Applied</span>', dodo_migration_badge('applied'));
        $this->assertSame('<span class="badge ok">Baselined</span>', dodo_migration_badge('baseline'));
        $this->assertSame('<span class="badge fail">Failed</span>', dodo_migration_badge('failed'));
    }

    public function testPathsWhenServedFromASubfolder(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/dodocd/index.php';
        $_SERVER['REQUEST_URI'] = '/dodocd/sites/main-site/?tab=log';

        $this->assertSame('/dodocd', dodo_base_path());
        $this->assertSame('/sites/main-site', dodo_request_path());
        $this->assertSame('/dodocd/login', dodo_url('login'));
        $this->assertSame('/dodocd/login', dodo_url('/login'));
        $this->assertSame('/dodocd/', dodo_url());
    }

    public function testPathsWhenServedFromTheWebRoot(): void
    {
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['REQUEST_URI'] = '/';

        $this->assertSame('', dodo_base_path());
        $this->assertSame('/', dodo_request_path());
        $this->assertSame('/api/sites', dodo_url('api/sites'));
    }

    public function testHttpsDetection(): void
    {
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['SERVER_PORT']);
        $_SERVER['HTTP_HOST'] = 'example.com';
        $this->assertFalse(dodo_is_https());
        $this->assertSame('http://example.com', dodo_origin());

        $_SERVER['HTTPS'] = 'off';
        $this->assertFalse(dodo_is_https());

        $_SERVER['HTTPS'] = 'on';
        $this->assertTrue(dodo_is_https());
        $this->assertSame('https://example.com', dodo_origin());

        unset($_SERVER['HTTPS']);
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'HTTPS';
        $this->assertTrue(dodo_is_https());

        unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
        $_SERVER['SERVER_PORT'] = '443';
        $this->assertTrue(dodo_is_https());
    }
}
