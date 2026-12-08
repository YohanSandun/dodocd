<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit;

use Dodo\Crypto;
use Dodo\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class CryptoTest extends TestCase
{
    private Crypto $crypto;
    private string $key;

    protected function setUp(): void
    {
        if (Crypto::backend() === null) {
            $this->markTestSkipped('Neither sodium nor OpenSSL AES-256-GCM is available.');
        }

        $this->key = Crypto::generateKey();
        $this->crypto = new Crypto($this->key);
    }

    public function testGeneratedKeysAreRandom32ByteBase64(): void
    {
        $this->assertSame(32, strlen(base64_decode($this->key, true)));
        $this->assertNotSame($this->key, Crypto::generateKey());
    }

    public static function invalidKeys(): array
    {
        return [
            'empty' => [''],
            'not base64' => ['not a key!'],
            'too short' => [base64_encode(str_repeat('k', 31))],
            'too long' => [base64_encode(str_repeat('k', 33))],
        ];
    }

    #[DataProvider('invalidKeys')]
    public function testRejectsInvalidKeys(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Crypto($key);
    }

    public function testRoundTrip(): void
    {
        foreach (['', 'secret', "p\u{e4}ss w0rd:with:colons", random_bytes(1000)] as $plaintext) {
            $this->assertSame($plaintext, $this->crypto->decrypt($this->crypto->encrypt($plaintext)));
        }
    }

    public function testPayloadNamesTheBackendAndUsesAFreshNonce(): void
    {
        $first = $this->crypto->encrypt('secret');

        $this->assertStringStartsWith(Crypto::backend() . ':', $first);
        $this->assertStringNotContainsString('secret', $first);
        $this->assertNotSame($first, $this->crypto->encrypt('secret'));
    }

    public function testWrongKeyCannotDecrypt(): void
    {
        $payload = $this->crypto->encrypt('secret');

        $this->expectException(RuntimeException::class);

        (new Crypto(Crypto::generateKey()))->decrypt($payload);
    }

    public function testTamperedPayloadIsRejected(): void
    {
        [$backend, $data] = explode(':', $this->crypto->encrypt('secret'), 2);
        $raw = base64_decode($data);
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);

        $this->expectException(RuntimeException::class);

        $this->crypto->decrypt($backend . ':' . base64_encode($raw));
    }

    public static function malformedPayloads(): array
    {
        return [
            'empty' => [''],
            'no backend' => ['c2VjcmV0'],
            'unknown backend' => ['rot13:c2VjcmV0'],
            'invalid base64' => ['openssl:***'],
            'truncated' => ['openssl:AAAA'],
        ];
    }

    #[DataProvider('malformedPayloads')]
    public function testMalformedPayloadsAreRejected(string $payload): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not decrypt value.');

        $this->crypto->decrypt($payload);
    }

    /** A value encrypted on a host with OpenSSL must still decrypt after moving to one with sodium, and the reverse. */
    public function testDecryptsOpensslPayloadsWhateverTheCurrentBackend(): void
    {
        if (!function_exists('openssl_encrypt')) {
            $this->markTestSkipped('OpenSSL is not available.');
        }

        $iv = random_bytes(12);
        $cipher = openssl_encrypt('secret', 'aes-256-gcm', base64_decode($this->key), OPENSSL_RAW_DATA, $iv, $tag, '', 16);

        $this->assertSame('secret', $this->crypto->decrypt('openssl:' . base64_encode($iv . $tag . $cipher)));
    }

    public function testDecryptsSodiumPayloadsWhenSodiumIsAvailable(): void
    {
        if (!function_exists('sodium_crypto_secretbox')) {
            $this->markTestSkipped('sodium is not available.');
        }

        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox('secret', $nonce, base64_decode($this->key));

        $this->assertSame('secret', $this->crypto->decrypt('sodium:' . base64_encode($nonce . $cipher)));
    }
}
