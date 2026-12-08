<?php

declare(strict_types=1);

namespace Dodo\Tests\Unit\Update;

use Dodo\Tests\TestCase;
use Dodo\Update\Signature;
use Dodo\Update\UpdateException;
use PHPUnit\Framework\Attributes\DataProvider;

final class SignatureTest extends TestCase
{
    public function testMissingSignatureMeansUnsigned(): void
    {
        $this->assertSame('unsigned', Signature::verify('{"name":"dodocd"}', null)['status']);
    }

    public static function badSignatures(): array
    {
        return [
            'empty' => [''],
            'not base64' => ['*** not base64 ***'],
            'random bytes' => [base64_encode(random_bytes(72))],
        ];
    }

    #[DataProvider('badSignatures')]
    public function testRejectsSignaturesThatDoNotMatch(string $signature): void
    {
        if (!function_exists('openssl_verify')) {
            $this->markTestSkipped('OpenSSL is not available.');
        }

        $this->expectException(UpdateException::class);
        $this->expectExceptionMessage('The package signature does not match');

        Signature::verify('{"name":"dodocd"}', $signature);
    }

    public function testTrustedKeysAreValidP256PublicKeys(): void
    {
        if (!function_exists('openssl_pkey_get_public')) {
            $this->markTestSkipped('OpenSSL is not available.');
        }

        $this->assertNotEmpty(Signature::PUBLIC_KEYS);
        foreach (Signature::PUBLIC_KEYS as $pem) {
            $key = openssl_pkey_get_public($pem);
            $this->assertNotFalse($key);
            $details = openssl_pkey_get_details($key);
            $this->assertSame(OPENSSL_KEYTYPE_EC, $details['type']);
            $this->assertSame('prime256v1', $details['ec']['curve_name']);
        }
    }
}
