<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit\Auth;

use Dodo\Auth\ApiToken;
use Dodo\Tests\TestCase;
use PDO;

final class ApiTokenTest extends TestCase
{
    private PDO $pdo;
    private int $siteId;
    private array $server;

    protected function setUp(): void
    {
        $this->pdo = $this->database();
        $this->siteId = $this->insertSite($this->pdo);
        $this->server = $_SERVER;
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_DODO_TOKEN']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        parent::tearDown();
    }

    public function testGeneratesPrefixedRandomTokens(): void
    {
        $token = ApiToken::generate();

        $this->assertMatchesRegularExpression('/^dodo_[0-9a-f]{64}$/', $token['token']);
        $this->assertSame(substr($token['token'], 0, 12), $token['prefix']);
        $this->assertSame(hash('sha256', $token['token']), $token['hash']);
        $this->assertNotSame($token['token'], ApiToken::generate()['token']);
    }

    public function testStoresOnlyTheHash(): void
    {
        $token = ApiToken::create($this->pdo, $this->siteId, 'GitHub Actions');

        $stored = $this->pdo->query('SELECT * FROM api_tokens')->fetch();
        $this->assertSame(hash('sha256', $token['token']), $stored['token_hash']);
        $this->assertNotContains($token['token'], $stored);
        $this->assertSame('GitHub Actions', $token['name']);
    }

    public function testAuthenticatesAValidTokenAndRecordsUse(): void
    {
        $token = ApiToken::create($this->pdo, $this->siteId, 'CI');

        $auth = ApiToken::authenticate($this->pdo, $token['token']);

        $this->assertSame('main-site', $auth['site']['slug']);
        $this->assertSame($token['id'], (int) $auth['token']['id']);
        $this->assertNotNull($this->pdo->query('SELECT last_used_at FROM api_tokens')->fetchColumn());
    }

    public function testRejectsUnknownAndRevokedTokens(): void
    {
        $token = ApiToken::create($this->pdo, $this->siteId, 'CI');

        $this->assertNull(ApiToken::authenticate($this->pdo, 'dodo_' . str_repeat('0', 64)));
        $this->assertNull(ApiToken::authenticate($this->pdo, ''));

        ApiToken::revoke($this->pdo, $this->siteId, $token['id']);
        $this->assertNull(ApiToken::authenticate($this->pdo, $token['token']));
    }

    public function testRevokesOnlyTheSitesOwnActiveTokens(): void
    {
        $token = ApiToken::create($this->pdo, $this->siteId, 'CI');
        $otherSite = $this->insertSite($this->pdo, 'other');

        $this->assertNull(ApiToken::revoke($this->pdo, $otherSite, $token['id']));
        $this->assertSame(['id' => $token['id'], 'name' => 'CI', 'prefix' => $token['prefix']],
            array_map(fn ($v) => is_numeric($v) ? (int) $v : $v, ApiToken::revoke($this->pdo, $this->siteId, $token['id'])));
        $this->assertNull(ApiToken::revoke($this->pdo, $this->siteId, $token['id']), 'Already revoked.');
    }

    public function testListsActiveTokensFirstWithoutHashes(): void
    {
        $first = ApiToken::create($this->pdo, $this->siteId, 'first');
        $second = ApiToken::create($this->pdo, $this->siteId, 'second');
        $third = ApiToken::create($this->pdo, $this->siteId, 'third');
        ApiToken::revoke($this->pdo, $this->siteId, $third['id']);

        $tokens = ApiToken::forSite($this->pdo, $this->siteId);

        $this->assertSame([$second['id'], $first['id'], $third['id']], array_map('intval', array_column($tokens, 'id')));
        $this->assertArrayNotHasKey('token_hash', $tokens[0]);
    }

    public function testValidatesNames(): void
    {
        $this->assertSame([], ApiToken::validateName($this->pdo, $this->siteId, 'GitHub Actions'));
        $this->assertStringContainsString('Give the token a name', ApiToken::validateName($this->pdo, $this->siteId, '')[0]);
        $this->assertStringContainsString('invalid characters', ApiToken::validateName($this->pdo, $this->siteId, "bad \xC3")[0]);
        $this->assertStringContainsString('at most 100', ApiToken::validateName($this->pdo, $this->siteId, str_repeat('a', 101))[0]);
        $this->assertSame([], ApiToken::validateName($this->pdo, $this->siteId, str_repeat("\u{e6}", 100)), 'Length counts characters, not bytes.');
    }

    public function testNamesAreUniqueAmongTheSitesActiveTokens(): void
    {
        $token = ApiToken::create($this->pdo, $this->siteId, 'Deploy');
        $otherSite = $this->insertSite($this->pdo, 'other');

        $this->assertStringContainsString('already has an active token', ApiToken::validateName($this->pdo, $this->siteId, 'deploy')[0]);
        $this->assertSame([], ApiToken::validateName($this->pdo, $otherSite, 'Deploy'));

        ApiToken::revoke($this->pdo, $this->siteId, $token['id']);
        $this->assertSame([], ApiToken::validateName($this->pdo, $this->siteId, 'Deploy'));
    }

    public function testReadsBearerToken(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer dodo_abc';
        $this->assertSame('dodo_abc', ApiToken::fromRequest());

        $_SERVER['HTTP_AUTHORIZATION'] = '  bearer   dodo_abc  ';
        $this->assertSame('dodo_abc', ApiToken::fromRequest());
    }

    public function testReadsAuthorizationCopiedByRewrite(): void
    {
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer dodo_rewritten';

        $this->assertSame('dodo_rewritten', ApiToken::fromRequest());
    }

    public function testFallsBackToTheDodoTokenHeader(): void
    {
        $_SERVER['HTTP_X_DODO_TOKEN'] = ' dodo_fallback ';
        $this->assertSame('dodo_fallback', ApiToken::fromRequest());

        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic dXNlcjpwYXNz';
        $this->assertSame('dodo_fallback', ApiToken::fromRequest(), 'Other schemes are ignored.');
    }

    public function testNoTokenInTheRequest(): void
    {
        $this->assertNull(ApiToken::fromRequest());
    }
}
