<?php

declare(strict_types=1);

namespace BitApps\FM\Tests;

use BitApps\FM\Http\Services\ZipJob\DownloadOutput;
use BitApps\FM\Http\Services\ZipJob\ZipFileSender;
use BitApps\FM\Providers\FileManager\Zip\FinishedZip;
use BitApps\FM\Providers\FileManager\Zip\ZipWriterException;

require_once __DIR__ . '/ZipJobTestCase.php';

/**
 * B3e / S11: a finished zip is sent whole (200) or as one byte range (206), with safe headers, in chunks.
 *
 * @internal
 *
 * @coversNothing
 */
final class ZipFileSenderTest extends ZipJobTestCase
{
    private FinishedZip $zip;

    private string $bytes;

    private DownloadOutput $output;

    /**
     * Finishes a job, opens its zip, and prepares a recording output.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $service = $this->service();
        $id      = $this->startJob()->id();
        $service->step($id);
        $this->zip    = new FinishedZip($service->openFinished($id), $service->status($id));
        $this->bytes  = file_get_contents($this->zip->path());
        $this->output = self::recordingOutput();
    }

    /**
     * Releases the job lock before the temp folder goes.
     */
    protected function tearDown(): void
    {
        $this->zip->close();
        parent::tearDown();
    }

    public function testWholeZipIsSentWithSafeHeaders(): void
    {
        (new ZipFileSender($this->output))->send($this->zip);

        $this->assertSame(200, $this->output->status);
        $this->assertSame($this->bytes, $this->output->body);
        $this->assertSame([
            'Content-Length'         => (string) \strlen($this->bytes),
            'Content-Type'           => 'application/zip',
            'Content-Disposition'    => 'attachment; filename="files.zip"; filename*=UTF-8\'\'files.zip',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'no-store',
            'Accept-Ranges'          => 'bytes',
            'ETag'                   => $this->zip->etag(),
        ], $this->output->headers);
    }

    public function testOneRangeIsSentAsPartialContent(): void
    {
        (new ZipFileSender($this->output))->send($this->zip, 'bytes=10-19');

        $this->assertSame(206, $this->output->status);
        $this->assertSame(substr($this->bytes, 10, 10), $this->output->body);
        $this->assertSame('10', $this->output->headers['Content-Length']);
        $this->assertSame('bytes 10-19/' . \strlen($this->bytes), $this->output->headers['Content-Range']);
    }

    public function testOpenEndedRangeResumesToTheEnd(): void
    {
        (new ZipFileSender($this->output))->send($this->zip, 'bytes=100-');

        $this->assertSame(206, $this->output->status);
        $this->assertSame(substr($this->bytes, 100), $this->output->body);
    }

    public function testRangePastTheEndIsNotSatisfiable(): void
    {
        $size = \strlen($this->bytes);

        (new ZipFileSender($this->output))->send($this->zip, 'bytes=' . $size . '-');

        $this->assertSame(416, $this->output->status);
        $this->assertSame('bytes */' . $size, $this->output->headers['Content-Range']);
        $this->assertSame('0', $this->output->headers['Content-Length']);
        $this->assertSame('', $this->output->body);
    }

    public function testSeveralRangesGetTheWholeZip(): void
    {
        (new ZipFileSender($this->output))->send($this->zip, 'bytes=0-1,5-6');

        $this->assertSame(200, $this->output->status);
        $this->assertSame($this->bytes, $this->output->body);
    }

    public function testRangeIsUsedOnlyWhenIfRangeMatchesTheEtag(): void
    {
        (new ZipFileSender($this->output))->send($this->zip, 'bytes=0-9', '"another-zip"');
        $this->assertSame(200, $this->output->status);

        $matching = self::recordingOutput();
        (new ZipFileSender($matching))->send($this->zip, 'bytes=0-9', $this->zip->etag());
        $this->assertSame(206, $matching->status);
    }

    public function testBodyIsSentInChunks(): void
    {
        (new ZipFileSender($this->output, 1000))->send($this->zip);

        $this->assertSame((int) ceil(\strlen($this->bytes) / 1000), $this->output->writes);
        $this->assertSame($this->bytes, $this->output->body);
    }

    public function testMissingZipFailsBeforeAnyOutput(): void
    {
        unlink($this->zip->path());

        try {
            (new ZipFileSender($this->output))->send($this->zip);
            $this->fail('A missing zip must throw.');
        } catch (ZipWriterException $e) {
            $this->assertSame(0, $this->output->status);
        }
    }

    /**
     * Returns an output that records the status, headers, body and number of writes.
     */
    private static function recordingOutput(): DownloadOutput
    {
        return new class() implements DownloadOutput {
            public int $status = 0;

            public array $headers = [];

            public string $body = '';

            public int $writes = 0;

            public function begin(int $status, array $headers): void
            {
                $this->status  = $status;
                $this->headers = $headers;
            }

            public function write(string $bytes): void
            {
                $this->body .= $bytes;
                ++$this->writes;
            }
        };
    }
}
