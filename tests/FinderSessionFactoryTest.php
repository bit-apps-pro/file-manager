<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Providers\FileManager\FinderSessionFactory;
use elFinderSessionInterface;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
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

    public function testSessionKeepsElfinderDefaults(): void
    {
        WP_Mock::userFunction('is_ssl', ['return' => true]);

        $session = FinderSessionFactory::create();
        $keys    = (new ReflectionProperty($session, 'keys'))->getValue($session);
        $cookie  = (new ReflectionMethod($session, 'getSessionCookieParams'))->invoke($session);

        $this->assertSame(['default' => 'elFinderCaches', 'netvolume' => 'elFinderNetVolumes'], $keys);
        $this->assertSame('/', $cookie['path']);
        $this->assertTrue($cookie['httponly']);
        $this->assertSame('Lax', $cookie['samesite']);
        $this->assertTrue($cookie['secure']);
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
