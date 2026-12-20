<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\Secret\SecretBox;
use BitApps\FM\Drive\Secret\SecretUnreadable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Drive secrets are sealed with a key from the site salt and cannot be read with another salt or from broken text.
 *
 * @internal
 *
 * @coversNothing
 */
class SecretBoxTest extends TestCase
{
    private const SALT = 'site-salt-A';

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }
    }

    public function testSealThenOpenGivesTheSameSecrets(): void
    {
        $box     = new SecretBox(self::SALT);
        $secrets = ['access_key' => 'AK', 'secret_key' => 'SK'];

        $this->assertSame($secrets, $box->open($box->seal($secrets)));
    }

    public function testSealsAndOpensAString(): void
    {
        $box    = new SecretBox(self::SALT);
        $plain  = '  pässwörd ✓ ';
        $sealed = $box->sealString($plain);

        $this->assertStringStartsWith('v1:', $sealed);
        $this->assertStringNotContainsString('pässwörd', $sealed);
        $this->assertSame($plain, $box->openString($sealed));
    }

    public function testOpenStringRefusesAnotherSalt(): void
    {
        $sealed = (new SecretBox(self::SALT))->sealString('a passphrase here');

        $this->expectException(SecretUnreadable::class);

        (new SecretBox('site-salt-B'))->openString($sealed);
    }

    public function testSealedTextHoldsNoPlainSecret(): void
    {
        $sealed = (new SecretBox(self::SALT))->seal(['secret_key' => 'VERY-SECRET']);

        $this->assertStringNotContainsString('VERY-SECRET', $sealed);
        $this->assertStringStartsWith('v1:', $sealed);
    }

    public function testTwoSealsOfTheSameDataDiffer(): void
    {
        $box = new SecretBox(self::SALT);

        $this->assertNotSame($box->seal(['k' => 'v']), $box->seal(['k' => 'v']));
    }

    public function testOtherSaltCannotOpen(): void
    {
        $sealed = (new SecretBox(self::SALT))->seal(['k' => 'v']);

        $this->expectException(SecretUnreadable::class);
        (new SecretBox('site-salt-B'))->open($sealed);
    }

    #[DataProvider('brokenTexts')]
    public function testBrokenInputCannotOpen(string $sealed): void
    {
        try {
            (new SecretBox(self::SALT))->open($sealed);
            $this->fail('Broken text was opened.');
        } catch (SecretUnreadable $e) {
            $this->assertStringNotContainsString('short', $e->getMessage());
            $this->assertStringNotContainsString('abc', $e->getMessage());
        }
    }

    public static function brokenTexts(): array
    {
        return [
            'empty'            => [''],
            'unknown version'  => ['v2:abc'],
            'not base64'       => ['v1:!!!'],
            'too short'        => ['v1:' . base64_encode('short')],
            'not an array'     => [self::sealRaw('"just a string"')],
        ];
    }

    private static function sealRaw(string $json): string
    {
        $key   = hash_hkdf('sha256', self::SALT, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'bit-file-manager:drive-secrets:v1');
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($json, $nonce, $key));
    }
}
