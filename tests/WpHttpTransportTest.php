<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Drive\Http\ConnectionLost;
use BitApps\FM\Drive\Http\EndpointGuard;
use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Drive\Http\WpHttpTransport;
use PHPUnit\Framework\TestCase;
use WP_Error;
use WP_Mock;

require_once __DIR__ . '/Drive/WpErrorStub.php';

/**
 * The WordPress HTTP transport: guarded, no redirects, capped timeout, and errors that never leak signed URLs.
 *
 * @internal
 *
 * @coversNothing
 */
class WpHttpTransportTest extends TestCase
{
    private array $args = [];

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        WP_Mock::setUp();
        WP_Mock::userFunction('is_wp_error', ['return' => static fn ($value) => $value instanceof WP_Error]);
        WP_Mock::userFunction('wp_remote_retrieve_response_code', ['return' => static fn ($r) => $r['response']['code']]);
        WP_Mock::userFunction('wp_remote_retrieve_headers', ['return' => static fn ($r) => $r['headers']]);
        WP_Mock::userFunction('wp_remote_retrieve_body', ['return' => static fn ($r) => $r['body']]);
    }

    protected function tearDown(): void
    {
        WP_Mock::tearDown();
    }

    public function testWpErrorBecomesSafeStorageException(): void
    {
        $this->answer(new WP_Error('http_request_failed', 'cURL error 28: timed out for https://b.example.com/k?X-Amz-Signature=SECRET'));

        try {
            self::transport()->send(new HttpRequest('GET', 'https://b.example.com/k?X-Amz-Signature=SECRET'));
            $this->fail('No exception.');
        } catch (StorageException $e) {
            $this->assertStringNotContainsString('SECRET', $e->getMessage());
            $this->assertStringContainsString('timed out', $e->getMessage());
        }
    }

    public function testCutOffAnswerIsAConnectionLost(): void
    {
        $this->answer(new WP_Error('http_request_failed', 'cURL error 18: transfer closed with 6852608 bytes remaining to read'));

        $this->expectException(ConnectionLost::class);
        self::transport()->send(new HttpRequest('GET', 'https://b.example.com/k'));
    }

    public function testTimeoutIsNotAConnectionLost(): void
    {
        $this->answer(new WP_Error('http_request_failed', 'cURL error 28: Operation timed out with 18 bytes received'));

        try {
            self::transport()->send(new HttpRequest('GET', 'https://b.example.com/k'));
            $this->fail('No exception.');
        } catch (StorageException $e) {
            $this->assertNotInstanceOf(ConnectionLost::class, $e);
        }
    }

    public function testRedirectsAreNotFollowedAndTimeoutIsCapped(): void
    {
        $this->answer(['response' => ['code' => 200], 'headers' => [], 'body' => '']);

        self::transport()->send(new HttpRequest('GET', 'https://b.example.com/k'));

        $this->assertSame(0, $this->args['redirection']);
        $this->assertSame(20, $this->args['timeout']);
        $this->assertFalse($this->args['stream']);
    }

    public function testRequestTimeoutOverridesTheDefault(): void
    {
        $this->answer(['response' => ['code' => 200], 'headers' => [], 'body' => '']);

        self::transport()->send(new HttpRequest('GET', 'https://b.example.com/k', [], '', '/tmp/x', 300));

        $this->assertSame(300, $this->args['timeout']);
        $this->assertTrue($this->args['stream']);
        $this->assertSame('/tmp/x', $this->args['filename']);
    }

    public function testResponseHeadersAreLowerCase(): void
    {
        $this->answer(['response' => ['code' => 206], 'headers' => ['ETag' => '"abc"'], 'body' => 'hi']);

        $response = self::transport()->send(new HttpRequest('GET', 'https://b.example.com/k'));

        $this->assertSame('"abc"', $response->header('etag'));
        $this->assertSame(206, $response->status());
        $this->assertTrue($response->isOk());
    }

    public function testGuardRunsBeforeTheRequest(): void
    {
        WP_Mock::userFunction('wp_remote_request', ['times' => 0]);

        $this->expectException(StorageException::class);
        self::transport()->send(new HttpRequest('GET', 'http://b.example.com/k'));
    }

    private function answer($response): void
    {
        WP_Mock::userFunction('wp_remote_request', [
            'return' => function (string $url, array $args) use ($response) {
                $this->args = $args;

                return $response;
            },
        ]);
    }

    private static function transport(): WpHttpTransport
    {
        return new WpHttpTransport(new EndpointGuard(false, static fn (): array => ['52.216.1.1']));
    }
}
