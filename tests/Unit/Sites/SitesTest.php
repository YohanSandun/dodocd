<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit\Sites;

use Dodo\AppDb\Connection;
use Dodo\Auth\ApiToken;
use Dodo\Crypto;
use Dodo\Installer\Installer;
use Dodo\Path;
use Dodo\Sites\Sites;
use Dodo\Tests\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

final class SitesTest extends TestCase
{
    private PDO $pdo;
    private string $target;
    private string $dataDir;
    private Crypto $crypto;

    protected function setUp(): void
    {
        $this->pdo = $this->database();
        $this->target = $this->tempDir();
        $this->dataDir = $this->tempDir();
        $this->crypto = new Crypto(Crypto::generateKey());
    }

    private function site(array $overrides = []): array
    {
        return $overrides + ['name' => 'Main site', 'url' => 'https://example.com', 'target_path' => $this->target];
    }

    private function db(array $overrides = []): array
    {
        return array_merge(['host' => 'localhost', 'port' => 3306, 'name' => 'app', 'username' => 'app', 'password' => 'pw'], $overrides);
    }

    public static function slugs(): array
    {
        return [
            ['Main site', 'main-site'],
            ['  Hello, World!! ', 'hello-world'],
            ['Shop 2.0', 'shop-2-0'],
            ['already-a-slug', 'already-a-slug'],
            ['!!!', 'site'],
            ['', 'site'],
            ['New', 'site'],
        ];
    }

    #[DataProvider('slugs')]
    public function testSlug(string $name, string $expected): void
    {
        $this->assertSame($expected, Sites::slug($name));
    }

    public function testCreateStoresTheSiteAndReturnsAWorkingToken(): void
    {
        $created = Sites::create($this->pdo, $this->site(), $this->dataDir);

        $this->assertSame('main-site', $created['slug']);
        $site = Sites::find($this->pdo, 'main-site');
        $this->assertSame($created['id'], (int) $site['id']);
        $this->assertSame($this->target, $site['target_path']);
        $this->assertSame('[]', $site['excluded_paths']);
        $this->assertSame('main-site', ApiToken::authenticate($this->pdo, $created['token'])['site']['slug']);
    }

    public function testCreateKeepsSlugsUnique(): void
    {
        Sites::create($this->pdo, $this->site(), $this->dataDir);
        Sites::create($this->pdo, $this->site(), $this->dataDir);

        $this->assertSame('main-site-3', Sites::create($this->pdo, $this->site(), $this->dataDir)['slug']);
    }

    public function testFindReturnsNullForUnknownSlugs(): void
    {
        $this->assertNull(Sites::find($this->pdo, 'missing'));
    }

    public function testUpdateKeepsTheSlugAndResetsTheReleaseWhenTheFolderChanges(): void
    {
        $created = Sites::create($this->pdo, $this->site(), $this->dataDir);
        $this->pdo->exec("INSERT INTO releases (site_id, path, created_at) VALUES ({$created['id']}, '/r/1', '2026-01-01 00:00:00')");
        $this->pdo->exec("UPDATE sites SET current_release_id = 1 WHERE id = {$created['id']}");

        $existing = Sites::find($this->pdo, 'main-site');
        $this->assertFalse(Sites::update($this->pdo, $existing, $this->site(['name' => 'Renamed']), $this->dataDir));
        $this->assertSame(1, (int) Sites::find($this->pdo, 'main-site')['current_release_id']);

        $newTarget = $this->tempDir();
        $this->assertTrue(Sites::update($this->pdo, $existing, $this->site(['name' => 'Renamed', 'target_path' => $newTarget]), $this->dataDir));

        $site = Sites::find($this->pdo, 'main-site');
        $this->assertSame('Renamed', $site['name']);
        $this->assertSame($newTarget, $site['target_path']);
        $this->assertNull($site['current_release_id']);
    }

    public function testValidSiteHasNoErrors(): void
    {
        $this->assertSame([], Sites::validate($this->site(), $this->dataDir, $this->pdo));
    }

    public function testValidatesNameAndUrl(): void
    {
        $errors = Sites::validate($this->site(['name' => '', 'url' => 'ftp://example.com']), $this->dataDir);

        $this->assertSame(['Name is required.', 'Enter the site URL, starting with http:// or https://.'], $errors);
    }

    public function testTargetMustBeAnExistingAbsoluteFolder(): void
    {
        $this->assertSame(['The target path must be absolute.'], Sites::validate($this->site(['target_path' => 'public_html']), $this->dataDir));
        $this->assertSame(['The target path does not exist or PHP cannot reach it.'],
            Sites::validate($this->site(['target_path' => $this->target . '/missing']), $this->dataDir));
    }

    public function testTargetCannotBeInsideDodocdOrItsData(): void
    {
        $this->assertStringContainsString('DodoCD\'s own folder',
            Sites::validate($this->site(['target_path' => DODO_AGENT]), $this->dataDir)[0]);
        $this->assertStringContainsString('DodoCD\'s own folder',
            Sites::validate($this->site(['target_path' => DODO_ROOT]), $this->dataDir)[0]);

        mkdir($this->dataDir . '/releases');
        $this->assertStringContainsString('data directory',
            Sites::validate($this->site(['target_path' => $this->dataDir . '/releases']), $this->dataDir)[0]);
    }

    public function testTargetCannotOverlapAnotherSite(): void
    {
        $existing = Sites::create($this->pdo, $this->site(['name' => 'Shop']), $this->dataDir);
        mkdir($this->target . '/blog');

        $inside = Sites::validate($this->site(['target_path' => $this->target . '/blog']), $this->dataDir, $this->pdo);
        $this->assertStringContainsString('overlaps the folder of "Shop"', $inside[0]);

        $this->assertSame([], Sites::validate($this->site(), $this->dataDir, $this->pdo, $existing['id']),
            'A site does not overlap with itself when it is edited.');
    }

    public function testExcludedPathsCoverDodocdInsideTheTarget(): void
    {
        $this->assertSame([basename(DODO_ROOT)], Installer::excludedPaths(dirname(DODO_ROOT), $this->dataDir));
        $this->assertSame([], Installer::excludedPaths($this->target, $this->dataDir));

        mkdir($this->target . '/.dodocd-data');
        $this->assertSame(['.dodocd-data'], Installer::excludedPaths($this->target, $this->target . '/.dodocd-data'));
    }

    public function testDatabaseSettingsAreStoredEncrypted(): void
    {
        $siteId = $this->insertSite($this->pdo);

        Sites::saveDatabase($this->pdo, $siteId, $this->db(['password' => 's3cret']), $this->crypto);
        Sites::saveDatabase($this->pdo, $siteId, $this->db(['password' => 'n3w']), $this->crypto);

        $row = Connection::row($this->pdo, $siteId);
        $this->assertStringNotContainsString('n3w', $row['password_enc']);
        $this->assertSame($this->db(['password' => 'n3w']), Connection::forSite($this->pdo, $siteId, $this->crypto));

        Sites::removeDatabase($this->pdo, $siteId);
        $this->assertNull(Connection::forSite($this->pdo, $siteId, $this->crypto));
    }

    public function testStoredPasswordNeedsTheRightKey(): void
    {
        $siteId = $this->insertSite($this->pdo);
        Sites::saveDatabase($this->pdo, $siteId, $this->db(), $this->crypto);

        $this->expectExceptionMessage('can\'t be decrypted');

        Connection::forSite($this->pdo, $siteId, new Crypto(Crypto::generateKey()));
    }

    public function testBlankPasswordReusesTheStoredOneOnlyForTheSameServer(): void
    {
        $siteId = $this->insertSite($this->pdo);
        Sites::saveDatabase($this->pdo, $siteId, $this->db(['password' => 's3cret']), $this->crypto);
        $row = Connection::row($this->pdo, $siteId);

        [$db, $errors] = Sites::databaseInput($this->db(['password' => '', 'name' => 'renamed']), $row, $this->crypto);
        $this->assertSame('s3cret', $db['password']);
        $this->assertNotContains('Enter the password again when you change the host, port or user.', $errors);

        foreach ([['host' => 'evil.example.com'], ['port' => 3307], ['username' => 'root']] as $change) {
            [$db, $errors] = Sites::databaseInput($this->db(['password' => ''] + $change), $row, $this->crypto);
            $this->assertSame('', $db['password']);
            $this->assertContains('Enter the password again when you change the host, port or user.', $errors);
        }
    }

    public function testFindsOtherSitesSharingADatabase(): void
    {
        $shop = $this->insertSite($this->pdo, 'shop');
        $blog = $this->insertSite($this->pdo, 'blog');
        Sites::saveDatabase($this->pdo, $shop, $this->db(), $this->crypto);

        $this->assertSame(['Shop'], Sites::sharingDatabase($this->pdo, $blog, $this->db()));
        $this->assertSame([], Sites::sharingDatabase($this->pdo, $shop, $this->db()));
        $this->assertSame([], Sites::sharingDatabase($this->pdo, $blog, $this->db(['name' => 'other'])));
    }

    public function testConnectionValidation(): void
    {
        $errors = Connection::validate($this->db(['host' => '', 'port' => 0]));

        $this->assertContains('Host, database name and user are required.', $errors);
        $this->assertContains('Port must be between 1 and 65535.', $errors);
        $this->assertNotContains('Port must be between 1 and 65535.', Connection::validate($this->db(['port' => 65535])));
    }
}
