<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit\Update;

use Dodo\Tests\TestCase;
use Dodo\Update\Releases;
use PDO;

final class ReleasesTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = $this->database();
    }

    private function cache(?string $latestVersion, ?string $checkedAt = null): void
    {
        $check = [
            'checked_at' => $checkedAt ?? dodo_now(),
            'latest' => $latestVersion === null ? null : [
                'version' => $latestVersion,
                'name' => "DodoCD {$latestVersion}",
                'url' => Releases::pageUrl() . "/tag/v{$latestVersion}",
                'package_url' => null,
                'published_at' => null,
            ],
            'error' => null,
        ];
        $this->pdo->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)')
            ->execute(['update_check', json_encode($check)]);
    }

    public function testNothingCachedBeforeTheFirstCheck(): void
    {
        $this->assertNull(Releases::cached($this->pdo));
        $this->assertNull(Releases::newer($this->pdo));
    }

    public function testReadsTheCachedCheck(): void
    {
        $this->cache('9.9.9', '2026-01-01 00:00:00');

        $cached = Releases::cached($this->pdo);

        $this->assertSame('2026-01-01 00:00:00', $cached['checked_at']);
        $this->assertSame('9.9.9', $cached['latest']['version']);
    }

    public function testOffersOnlyNewerReleases(): void
    {
        $this->cache('999.0.0');
        $this->assertSame('999.0.0', Releases::newer($this->pdo)['version']);

        $this->cache(DODO_VERSION);
        $this->assertNull(Releases::newer($this->pdo));

        $this->cache('0.0.1');
        $this->assertNull(Releases::newer($this->pdo));

        $this->cache(null);
        $this->assertNull(Releases::newer($this->pdo));
    }

    public function testCheckGoesStaleAfterTheInterval(): void
    {
        $this->assertTrue(Releases::stale(null));
        $this->assertFalse(Releases::stale(['checked_at' => dodo_now()]));

        $justInside = gmdate('Y-m-d H:i:s', time() - Releases::CHECK_EVERY_HOURS * 3600 + 60);
        $this->assertFalse(Releases::stale(['checked_at' => $justInside]));

        $tooOld = gmdate('Y-m-d H:i:s', time() - Releases::CHECK_EVERY_HOURS * 3600 - 60);
        $this->assertTrue(Releases::stale(['checked_at' => $tooOld]));
    }

    public function testPageUrl(): void
    {
        $this->assertSame('https://github.com/' . Releases::REPOSITORY . '/releases', Releases::pageUrl());
    }
}
