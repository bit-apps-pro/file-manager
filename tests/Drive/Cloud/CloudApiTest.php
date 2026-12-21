<?php

declare(strict_types=1);

namespace BitApps\FM\Tests\Drive\Cloud;

use BitApps\FM\Drive\Cloud\CloudApi;
use BitApps\FM\Drive\Http\ConnectionLost;
use BitApps\FM\Drive\Http\EndpointGuard;
use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\HttpTransport;
use BitApps\FM\Drive\Http\StorageException;
use BitApps\FM\Tests\Drive\FakeHttpTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../FakeHttpTransport.php';
require_once __DIR__ . '/FakeTokenSource.php';

/**
 * The API client of cloud storages: token header, one refresh on 401, Retry-After, redirects.
 *
 * @internal
 *
 * @coversNothing
 */
final class CloudApiTest extends TestCase
{
    private FakeHttpTransport $http;

    private FakeTokenSource $tokens;

    /**
     * @var int[]
     */
    private array $slept = [];

    protected function setUp(): void
    {
        if (!\defined('ABSPATH')) {
            \define('ABSPATH', '/tmp/');
        }

        $this->http   = new FakeHttpTransport();
        $this->tokens = new FakeTokenSource();
    }

    public function testAddsBearerToken(): void
    {
        $this->http->queue(new HttpResponse(200, [], '{}'));

        $this->api()->send(new HttpRequest('GET', 'https://api.example.com/files'));

        $this->assertSame('Bearer AT-1', self::header($this->http->sent()[0], 'Authorization'));
    }

    public function testUsesTheServiceAuthScheme(): void
    {
        $this->http->queue(new HttpResponse(200, [], '{}'));

        (new CloudApi($this->http, $this->tokens, 'Zoho-oauthtoken'))->send(new HttpRequest('GET', 'https://api.example.com/files'));

        $this->assertSame('Zoho-oauthtoken AT-1', self::header($this->http->sent()[0], 'Authorization'));
    }

    public function testRequestWithoutAuthHasNoToken(): void
    {
        $this->http->queue(new HttpResponse(200, [], '{}'));

        $this->api()->send(new HttpRequest('PUT', 'https://upload.example.com/session'), false);

        $this->assertNull(self::header($this->http->sent()[0], 'Authorization'));
    }

    public function testRefreshesOnceOn401(): void
    {
        $this->http->queue(new HttpResponse(401, [], ''));
        $this->http->queue(new HttpResponse(401, [], ''));

        $response = $this->api()->send(new HttpRequest('GET', 'https://api.example.com/files'));

        $this->assertSame(401, $response->status());
        $this->assertSame(1, $this->tokens->refreshes);
        $this->assertSame('Bearer AT-2', self::header($this->http->sent()[1], 'Authorization'));
    }

    public function testWaitsForRetryAfterOnce(): void
    {
        $this->http->queue(new HttpResponse(429, ['Retry-After' => '3'], ''));
        $this->http->queue(new HttpResponse(200, [], '{}'));

        $this->assertSame(200, $this->api()->send(new HttpRequest('GET', 'https://api.example.com/files'))->status());
        $this->assertSame([3], $this->slept);
    }

    public function testLongRetryAfterThrows(): void
    {
        $this->http->queue(new HttpResponse(503, ['Retry-After' => '60'], ''));

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('The cloud service is busy. Try again in a moment.');

        $this->api()->send(new HttpRequest('GET', 'https://api.example.com/files'));
    }

    public function testBusyWithoutRetryAfterThrows(): void
    {
        $this->http->queue(new HttpResponse(429, [], ''));

        $this->expectException(StorageException::class);

        $this->api()->send(new HttpRequest('GET', 'https://api.example.com/files'));
    }

    public function testRedirectToOtherHostDropsAuthorization(): void
    {
        $this->http->queue(new HttpResponse(302, ['Location' => '/v1/next'], ''));
        $this->http->queue(new HttpResponse(302, ['Location' => 'https://files.example.net/signed?sig=1'], ''));
        $this->http->queue(new HttpResponse(206, [], 'bytes'));

        $request  = new HttpRequest('GET', 'https://api.example.com/v1/content', ['Range' => 'bytes=0-4']);
        $response = $this->api()->send($request);

        $sent = $this->http->sent();
        $this->assertSame(206, $response->status());
        $this->assertSame('https://api.example.com/v1/next', $sent[1]->url());
        $this->assertSame('Bearer AT-1', self::header($sent[1], 'Authorization'));
        $this->assertSame('https://files.example.net/signed?sig=1', $sent[2]->url());
        $this->assertNull(self::header($sent[2], 'Authorization'));
        $this->assertSame('bytes=0-4', self::header($sent[2], 'Range'));
    }

    public function testRedirectStatusWithoutLocationIsReturned(): void
    {
        $this->http->queue(new HttpResponse(308, ['Range' => 'bytes=0-9'], ''));

        $this->assertSame(308, $this->api()->send(new HttpRequest('PUT', 'https://upload.example.com/s'), false)->status());
        $this->assertCount(1, $this->http->sent());
    }

    public function testTooManyRedirectsFail(): void
    {
        for ($i = 0; $i < 4; ++$i) {
            $this->http->queue(new HttpResponse(302, ['Location' => 'https://api.example.com/loop'], ''));
        }

        $this->expectException(StorageException::class);

        $this->api()->send(new HttpRequest('GET', 'https://api.example.com/loop'));
    }

    public function testRedirectToBlockedAddressFails(): void
    {
        $guard   = new EndpointGuard(false, static fn (string $host): array => $host === 'metadata.example.net' ? ['169.254.169.254'] : ['93.184.216.34']);
        $guarded = new class($guard, $this->http) implements HttpTransport {
            private EndpointGuard $guard;

            private HttpTransport $inner;

            public function __construct(EndpointGuard $guard, HttpTransport $inner)
            {
                $this->guard = $guard;
                $this->inner = $inner;
            }

            public function send(HttpRequest $request): HttpResponse
            {
                $this->guard->check($request->url());

                return $this->inner->send($request);
            }
        };
        $this->http->queue(new HttpResponse(302, ['Location' => 'https://metadata.example.net/latest'], ''));

        $this->expectException(StorageException::class);

        try {
            (new CloudApi($guarded, $this->tokens))->send(new HttpRequest('GET', 'https://api.example.com/files'));
        } finally {
            $this->assertCount(1, $this->http->sent());
        }
    }

    private static function header(HttpRequest $request, string $name): ?string
    {
        return array_change_key_case($request->headers())[strtolower($name)] ?? null;
    }

    public function testFileTransfersGetMoreTimeThanSmallCalls(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'bfm-api-');
        $this->http->queue(new HttpResponse(302, ['Location' => 'https://files.example.com/f'], ''));
        foreach (range(1, 3) as $ignored) {
            $this->http->queue(new HttpResponse(200, [], '{}'));
        }

        $this->api()->send(new HttpRequest('GET', 'https://api.example.com/content', [], '', $file));
        $this->api()->send(new HttpRequest('PUT', 'https://api.example.com/upload', [], str_repeat('x', 1048576)), false);
        $this->api()->send(new HttpRequest('POST', 'https://api.example.com/files', [], '{"name":"a"}'));
        unlink($file);

        $this->assertSame([300, 300, 300, 0], array_map(static fn (HttpRequest $sent): int => $sent->timeout(), $this->http->sent()));
    }

    public function testCutOffFileDownloadStartsAgainOnce(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'bfm-api-');
        $this->http->queue(new HttpResponse(302, ['Location' => 'https://files.example.com/old'], ''));
        $this->http->queueError(new ConnectionLost('cut off'));
        $this->http->queue(new HttpResponse(302, ['Location' => 'https://files.example.com/new'], ''));
        $this->http->queue(new HttpResponse(200, [], 'whole file'));

        $this->api()->send(new HttpRequest('GET', 'https://api.example.com/content', [], '', $file));
        $saved = file_get_contents($file);
        unlink($file);

        $this->assertSame('whole file', $saved);
        $this->assertSame('https://files.example.com/new', $this->http->sent()[3]->url());
    }

    public function testFileDownloadCutOffTwiceFails(): void
    {
        $this->http->queueError(new ConnectionLost('cut off'));
        $this->http->queueError(new ConnectionLost('cut off again'));

        $this->expectExceptionObject(new ConnectionLost('cut off again'));
        $this->api()->send(new HttpRequest('GET', 'https://api.example.com/content', [], '', '/tmp/never-written'));
    }

    #[DataProvider('requestsNotSentAgain')]
    public function testOtherFailedRequestsAreNotSentAgain(HttpRequest $request, StorageException $error): void
    {
        $this->http->queueError($error);

        try {
            $this->api()->send($request);
            $this->fail('No exception.');
        } catch (StorageException $caught) {
            $this->assertSame($error, $caught);
        }

        $this->assertCount(1, $this->http->sent());
    }

    public static function requestsNotSentAgain(): array
    {
        return [
            'an upload may have been stored' => [new HttpRequest('PUT', 'https://api.example.com/upload', [], 'x'), new ConnectionLost('cut off')],
            'a download that timed out'      => [new HttpRequest('GET', 'https://api.example.com/content', [], '', '/tmp/never-written'), new StorageException('timed out')],
        ];
    }

    private function api(): CloudApi
    {
        return new CloudApi($this->http, $this->tokens, 'Bearer', function (int $seconds): void {
            $this->slept[] = $seconds;
        });
    }
}
