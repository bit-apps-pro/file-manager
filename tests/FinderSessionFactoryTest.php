<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Providers\FileManager\FinderSessionFactory;
use elFinderSessionInterface;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use WP_Mock;

/**
 * @internal
 *
 * @coversNothing
 */
class FinderSessionFactoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WP_Mock::setUp();
    }

    protected function tearDown(): void
    {
        WP_Mock::tearDown();
        parent::tearDown();
    }

    public function testCookieIsNotSecureOnPlainHttp(): void
    {
        $this->assertFalse(FinderSessionFactory::options(false)['cookieParams']['secure']);
    }

    public function testCookieIsSecureOnHttps(): void
    {
        $this->assertTrue(FinderSessionFactory::options(true)['cookieParams']['secure']);
    }

    public function testOtherOptionsMatchElfinderDefaults(): void
    {
        $options = FinderSessionFactory::options(false);

        $this->assertFalse($options['base64encode']);
        $this->assertSame(['default' => 'elFinderCaches', 'netvolume' => 'elFinderNetVolumes'], $options['keys']);
        $this->assertSame('/', $options['cookieParams']['path']);
        $this->assertTrue($options['cookieParams']['httponly']);
        $this->assertSame('Lax', $options['cookieParams']['samesite']);
    }

    public function testCreateFollowsIsSsl(): void
    {
        WP_Mock::userFunction('is_ssl', ['return' => false]);

        $session = FinderSessionFactory::create();

        $this->assertInstanceOf(elFinderSessionInterface::class, $session);
        $cookie = (new ReflectionMethod($session, 'getSessionCookieParams'))->invoke($session);
        $this->assertFalse($cookie['secure']);
    }
}
