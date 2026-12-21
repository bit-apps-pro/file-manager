<?php

namespace BitApps\FM\Drive\S3;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink -- wp_delete_file() lets other code change the path and hides a failure before WordPress 6.7.

use BitApps\FM\Drive\Http\HttpRequest;
use BitApps\FM\Drive\Http\HttpResponse;
use BitApps\FM\Drive\Http\HttpTransport;
use BitApps\FM\Drive\Http\StorageException;
use DateTimeImmutable;
use SimpleXMLElement;

/**
 * The raw S3 API calls a drive needs, signed with SigV4 and sent through the guarded transport.
 */
final class S3Client
{
    private const PAYLOAD_HEADER = 'x-amz-content-sha256';

    private const DEFAULT_TYPE = 'application/octet-stream';

    private const TRANSFER_TIMEOUT = 300;

    private const NOT_FOUND = 404;

    private const ERROR_ROOT = '/^\s*(<\?xml[^>]*\?>\s*)?<Error>/';

    private S3Config $config;

    private SigV4Signer $signer;

    private HttpTransport $http;

    /**
     * @var callable(): DateTimeImmutable
     */
    private $clock;

    /**
     * Uses the config, signer and transport; the clock gives the signing time.
     */
    public function __construct(S3Config $config, SigV4Signer $signer, HttpTransport $http, ?callable $clock = null)
    {
        $this->config = $config;
        $this->signer = $signer;
        $this->http   = $http;
        $this->clock  = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now');
    }

    /**
     * Lists one page of keys and sub-prefixes under a prefix.
     *
     * @return array{objects: array<int, array{key: string, size: int, modified: int}>, prefixes: string[], next: ?string}
     */
    public function listObjects(string $prefix, string $delimiter = '/', ?string $token = null, int $maxKeys = 1000): array
    {
        $query = ['list-type' => '2', 'prefix' => $prefix, 'delimiter' => $delimiter, 'max-keys' => (string) $maxKeys];
        if ($token !== null) {
            $query['continuation-token'] = $token;
        }

        $xml     = self::xml($this->call('GET', '', $query)->body());
        $objects = [];
        foreach ($xml->Contents as $item) {
            $objects[] = ['key' => (string) $item->Key, 'size' => (int) $item->Size, 'modified' => (int) strtotime((string) $item->LastModified)];
        }

        $prefixes = [];
        foreach ($xml->CommonPrefixes as $item) {
            $prefixes[] = (string) $item->Prefix;
        }

        $next = (string) $xml->NextContinuationToken;

        return ['objects' => $objects, 'prefixes' => $prefixes, 'next' => $next === '' ? null : $next];
    }

    /**
     * Returns size, time and type of an object, or null when it does not exist.
     *
     * @return null|array{size: int, modified: int, type: string}
     */
    public function headObject(string $key): ?array
    {
        $response = $this->send(new HttpRequest('HEAD', $this->config->objectUrl($key)));
        if ($response->status() === self::NOT_FOUND) {
            return null;
        }

        $this->assertOk($response, $response->body());

        return [
            'size'     => (int) $response->header('content-length'),
            'modified' => (int) strtotime((string) $response->header('last-modified')),
            'type'     => (string) $response->header('content-type'),
        ];
    }

    /**
     * Streams an object (or a byte range of it) into a local file; on failure the file is removed.
     */
    public function getObjectToFile(string $key, string $file, ?string $range = null): void
    {
        $headers  = $range === null ? [] : ['range' => $range];
        $response = $this->send(new HttpRequest('GET', $this->config->objectUrl($key), $headers, '', $file, self::TRANSFER_TIMEOUT));
        if ($response->isOk()) {
            return;
        }

        $body = is_file($file) ? (string) file_get_contents($file) : $response->body();
        @unlink($file);
        $this->assertOk($response, $body);
    }

    /**
     * Returns a presigned GET URL for an object, valid for $seconds, with extra query values (such as a download name) signed in.
     *
     * @param array<string, string> $query
     */
    public function presignedGet(string $key, int $seconds, array $query = []): string
    {
        return $this->signer->presign('GET', $this->config->objectUrl($key, $query), ($this->clock)(), $seconds);
    }

    /**
     * Uploads a whole object in one request.
     */
    public function putObject(string $key, string $body, string $type = self::DEFAULT_TYPE): void
    {
        $this->call('PUT', $key, [], $body, ['content-type' => $type], self::TRANSFER_TIMEOUT);
    }

    /**
     * Copies an object inside the bucket (S3 limit: 5 GB).
     */
    public function copyObject(string $from, string $to): void
    {
        $this->call('PUT', $to, [], '', ['x-amz-copy-source' => '/' . $this->config->bucket() . '/' . S3Config::encodeKey($from)], self::TRANSFER_TIMEOUT);
    }

    /**
     * Deletes one object; a missing object is not an error.
     */
    public function deleteObject(string $key): void
    {
        $this->call('DELETE', $key);
    }

    /**
     * Deletes up to 1000 objects in one request and fails when any of them could not be deleted.
     *
     * @param string[] $keys
     */
    public function deleteObjects(array $keys): void
    {
        $body = '<Delete><Quiet>true</Quiet>';
        foreach ($keys as $key) {
            $body .= '<Object><Key>' . self::escape($key) . '</Key></Object>';
        }

        $body .= '</Delete>';
        $xml = self::xml($this->call('POST', '', ['delete' => ''], $body, ['content-md5' => base64_encode(md5($body, true))])->body());
        if (isset($xml->Error)) {
            throw new StorageException('Some files could not be deleted: ' . (string) $xml->Error->Code . '.');
        }
    }

    /**
     * Starts a multipart upload and returns its upload id.
     */
    public function createMultipartUpload(string $key, string $type = self::DEFAULT_TYPE): string
    {
        return (string) self::xml($this->call('POST', $key, ['uploads' => ''], '', ['content-type' => $type])->body())->UploadId;
    }

    /**
     * Uploads one part and returns its ETag.
     */
    public function uploadPart(string $key, string $uploadId, int $number, string $body): string
    {
        return (string) $this->call('PUT', $key, ['partNumber' => (string) $number, 'uploadId' => $uploadId], $body, [], self::TRANSFER_TIMEOUT)->header('etag');
    }

    /**
     * Joins the uploaded parts into the final object.
     *
     * @param array<int, string> $etags part number => ETag
     */
    public function completeMultipartUpload(string $key, string $uploadId, array $etags): void
    {
        ksort($etags);
        $body = '<CompleteMultipartUpload>';
        foreach ($etags as $number => $etag) {
            $body .= '<Part><PartNumber>' . (int) $number . '</PartNumber><ETag>' . self::escape($etag) . '</ETag></Part>';
        }

        $this->call('POST', $key, ['uploadId' => $uploadId], $body . '</CompleteMultipartUpload>', [], self::TRANSFER_TIMEOUT);
    }

    /**
     * Cancels a multipart upload so its parts are freed.
     */
    public function abortMultipartUpload(string $key, string $uploadId): void
    {
        $this->call('DELETE', $key, ['uploadId' => $uploadId]);
    }

    /**
     * Sends a signed request (timeout in seconds, 0 = transport default) and returns the answer, or throws on an error status or body.
     */
    private function call(string $method, string $key, array $query = [], string $body = '', array $headers = [], int $timeout = 0): HttpResponse
    {
        $response = $this->send(new HttpRequest($method, $this->config->objectUrl($key, $query), $headers, $body, null, $timeout));
        $this->assertOk($response, $response->body());

        return $response;
    }

    /**
     * Adds the payload hash, signs and sends the request.
     */
    private function send(HttpRequest $request): HttpResponse
    {
        $request = $request->withHeader(self::PAYLOAD_HEADER, hash('sha256', $request->body()));

        return $this->http->send($this->signer->sign($request, ($this->clock)()));
    }

    /**
     * Throws a safe StorageException for an error status, or for an <Error> body that S3 may send with status 200.
     */
    private function assertOk(HttpResponse $response, string $body): void
    {
        if ($response->isOk() && !preg_match(self::ERROR_ROOT, $body)) {
            return;
        }

        $code = (string) (self::xml($body)->Code ?? '');

        throw new StorageException('The storage service refused the request (' . ($code !== '' ? $code : 'HTTP ' . $response->status()) . ').', $response->status());
    }

    /**
     * Parses an S3 XML body without network access or entity expansion; a broken body reads as empty.
     */
    private static function xml(string $body): SimpleXMLElement
    {
        $xml = $body === '' ? false : @simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);

        return $xml instanceof SimpleXMLElement ? $xml : new SimpleXMLElement('<Empty/>');
    }

    /**
     * Escapes &, < and > for XML element text (quotes need no escaping there).
     */
    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_NOQUOTES, 'UTF-8');
    }
}
