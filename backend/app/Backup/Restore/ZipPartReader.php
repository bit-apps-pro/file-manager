<?php

namespace BitApps\FM\Backup\Restore;

use BitApps\FM\Providers\FileManager\Zip\FileOps;
use BitApps\FM\Providers\FileManager\Zip\HashState;
use BitApps\FM\Providers\FileManager\Zip\ZipCompression;
use BitApps\FM\Providers\FileManager\Zip\ZipRecords;
use HashContext;
use InvalidArgumentException;

\defined('ABSPATH') || exit();

// phpcs:disable WordPress.WP.AlternativeFunctions -- big local files are handled in parts; WP_Filesystem loads whole files and can ask for FTP login data.

/**
 * Extracts one of this plugin's own backup parts in short steps, without ZipArchive, which is not on every host and cannot resume.
 *
 * Every name in the central directory is checked before anything is written. Stored entries resume in the middle; a
 * deflated entry (at most 256 MB in a backup) is unpacked in one step. Sizes and CRC-32 must match the central records.
 */
final class ZipPartReader
{
    public const CHECK = 'check';

    public const EXTRACT = 'extract';

    private const CHUNK = 1048576;

    private const INFLATE_INPUT_CHUNK = 16384;

    private const END_RECORD_SIZE = 22;

    private const LOCATOR_SIZE = 20;

    private const ZIP64_END_SIZE = 56;

    private const CENTRAL_FIXED_SIZE = 46;

    private const ALLOWED_FLAGS = 0x0808;

    private const TYPE_MASK = 0170000;

    private const FILE_TYPE = 0100000;

    private const FOLDER_TYPE = 040000;

    private const FOLDER_SUFFIX = '/';

    private const FOLDER_MODE = 0755;

    private const CRC_ALGORITHM = 'crc32b';

    /**
     * @var resource
     */
    private $handle;

    private string $file;

    private string $sourceId;

    private int $centralOffset;

    private int $centralEnd;

    private int $entryCount;

    /**
     * Keeps the open part and its central directory position.
     *
     * @param resource $handle
     */
    private function __construct($handle, string $file, string $sourceId, int $centralOffset, int $centralSize, int $entryCount)
    {
        $this->handle        = $handle;
        $this->file          = $file;
        $this->sourceId      = $sourceId;
        $this->centralOffset = $centralOffset;
        $this->centralEnd    = $centralOffset + $centralSize;
        $this->entryCount    = $entryCount;
    }

    /**
     * Closes the part.
     */
    public function __destruct()
    {
        FileOps::close($this->handle);
    }

    /**
     * Opens a part and reads its end records, or throws DamagedPart.
     */
    public static function open(string $zipFile, string $sourceId): self
    {
        $handle = FileOps::open($zipFile, 'rb');

        try {
            [$offset, $size, $count] = self::centralDirectory($handle, $zipFile);
        } catch (DamagedPart $e) {
            FileOps::close($handle);

            throw $e;
        }

        return new self($handle, $zipFile, $sourceId, $offset, $size, $count);
    }

    /**
     * Returns the number of entries in the part.
     */
    public function entryCount(): int
    {
        return $this->entryCount;
    }

    /**
     * Checks every entry name, then extracts entries into the target folder until the deadline; returns the cursor to pass next time ('done' => true at the end).
     *
     * @param array $cursor [] to start; otherwise the array this method returned last
     */
    public function extractUntil(string $targetDir, array $cursor, int $deadlineNs): array
    {
        $cursor += $this->freshCursor(self::CHECK);
        while (true) {
            if ($cursor['entry'] === $this->entryCount) {
                if ($cursor['phase'] === self::EXTRACT) {
                    return ['phase' => self::EXTRACT, 'done' => true];
                }

                if ($cursor['offset'] !== $this->centralEnd) {
                    throw $this->damaged('the central directory is not valid');
                }

                $cursor = $this->freshCursor(self::EXTRACT);
            } else {
                $record = $this->centralRecord($cursor['offset']);
                $cursor = $cursor['phase'] === self::CHECK ? self::next($cursor, $record) : $this->extractEntry($targetDir, $record, $cursor, $deadlineNs);
            }

            if (hrtime(true) >= $deadlineNs) {
                return $cursor;
            }
        }
    }

    /**
     * Returns a cursor at the first central record for the given pass.
     */
    private function freshCursor(string $phase): array
    {
        return ['phase' => $phase, 'offset' => $this->centralOffset, 'entry' => 0, 'written' => 0, 'crc' => null];
    }

    /**
     * Finds the central directory from the end records (ZIP64 when needed); this plugin's parts have no zip comment.
     *
     * @param resource $handle
     *
     * @return int[] offset, size and entry count
     */
    private static function centralDirectory($handle, string $file): array
    {
        $fileSize = FileOps::size($handle);
        if ($fileSize < self::END_RECORD_SIZE) {
            throw DamagedPart::in($file, 'the part is too short');
        }

        $end = unpack('Vsignature/vdisk/vcentralDisk/vdiskCount/vcount/Vsize/Voffset/vcommentLength', self::readAt($handle, $fileSize - self::END_RECORD_SIZE, self::END_RECORD_SIZE, $file));
        if ($end['signature'] !== ZipRecords::SIGNATURE_END || $end['commentLength'] !== 0 || $end['disk'] !== 0 || $end['count'] !== $end['diskCount']) {
            throw DamagedPart::in($file, 'the zip end record is not valid');
        }

        $tail = self::END_RECORD_SIZE;
        if ($end['count'] === ZipRecords::MAX_UINT16 || $end['size'] === ZipRecords::ZIP64_LIMIT || $end['offset'] === ZipRecords::ZIP64_LIMIT) {
            [$end['offset'], $end['size'], $end['count'], $tail] = self::zip64Directory($handle, $file, $fileSize);
        }

        if ($end['offset'] + $end['size'] > $fileSize - $tail) {
            throw DamagedPart::in($file, 'the zip end record is not valid');
        }

        return [$end['offset'], $end['size'], $end['count']];
    }

    /**
     * Reads the ZIP64 locator and end record that sit right before the end record.
     *
     * @param resource $handle
     *
     * @return int[] offset, size, entry count and the byte length of all end records
     */
    private static function zip64Directory($handle, string $file, int $fileSize): array
    {
        $tail = self::END_RECORD_SIZE + self::LOCATOR_SIZE + self::ZIP64_END_SIZE;
        if ($fileSize < $tail) {
            throw DamagedPart::in($file, 'the zip end record is not valid');
        }

        $locator = unpack('Vsignature/Vdisk/Poffset/Vdisks', self::readAt($handle, $fileSize - self::END_RECORD_SIZE - self::LOCATOR_SIZE, self::LOCATOR_SIZE, $file));
        $endAt   = $fileSize - $tail;
        if ($locator['signature'] !== ZipRecords::SIGNATURE_ZIP64_LOCATOR || $locator['offset'] !== $endAt) {
            throw DamagedPart::in($file, 'the zip end record is not valid');
        }

        $end = unpack('Vsignature/PrecordSize/vmadeBy/vneeded/Vdisk/VcentralDisk/PdiskCount/Pcount/Psize/Poffset', self::readAt($handle, $endAt, self::ZIP64_END_SIZE, $file));
        if ($end['signature'] !== ZipRecords::SIGNATURE_ZIP64_END || $end['count'] !== $end['diskCount'] || $end['count'] < 0 || $end['size'] < 0 || $end['offset'] < 0) {
            throw DamagedPart::in($file, 'the zip end record is not valid');
        }

        return [$end['offset'], $end['size'], $end['count'], $tail];
    }

    /**
     * Reads and checks one central record: name, flags, method, file type and ZIP64 sizes.
     */
    private function centralRecord(int $offset): array
    {
        $fixed  = unpack('Vsignature/vmadeBy/vneeded/vflags/vmethod/Vdatetime/Vcrc/Vcompressed/Vsize/vnameLength/vextraLength/vcommentLength/vdisk/vinternal/Vexternal/Vlocal', $this->read($offset, self::CENTRAL_FIXED_SIZE));
        $length = self::CENTRAL_FIXED_SIZE + $fixed['nameLength'] + $fixed['extraLength'] + $fixed['commentLength'];
        if ($fixed['signature'] !== ZipRecords::SIGNATURE_CENTRAL || $offset + $length > $this->centralEnd) {
            throw $this->damaged('the central directory is not valid');
        }

        $rawName          = $this->read($offset + self::CENTRAL_FIXED_SIZE, $fixed['nameLength']);
        $record           = self::withZip64Sizes($fixed, $this->read($offset + self::CENTRAL_FIXED_SIZE + $fixed['nameLength'], $fixed['extraLength'])) + ['rawName' => $rawName, 'length' => $length];
        $record['folder'] = substr($rawName, -1) === self::FOLDER_SUFFIX;

        try {
            $record['path'] = RestorePath::check($this->sourceId, $rawName);
        } catch (InvalidArgumentException $e) {
            throw $this->damaged('an entry has an unsafe name');
        }

        $this->assertSupported($record);

        return $record;
    }

    /**
     * Throws unless the entry uses only what this plugin writes: UTF-8 flag, store or deflate, a plain file or folder.
     */
    private function assertSupported(array $record): void
    {
        if (($record['flags'] & ~self::ALLOWED_FLAGS) !== 0 || !\in_array($record['method'], [ZipCompression::STORE, ZipCompression::DEFLATE], true)) {
            throw $this->damaged('an entry uses an unknown compression');
        }

        $type = ($record['external'] >> 16) & self::TYPE_MASK;
        if ($type !== ($record['folder'] ? self::FOLDER_TYPE : self::FILE_TYPE) || ($record['folder'] && $record['size'] !== 0)) {
            throw $this->damaged('an entry is not a plain file or folder');
        }

        if ($record['method'] === ZipCompression::STORE && $record['compressed'] !== $record['size']) {
            throw $this->damaged('an entry does not match its header');
        }
    }

    /**
     * Replaces the 32-bit size and offset fields marked as full with the values in the ZIP64 extra field.
     */
    private static function withZip64Sizes(array $record, string $extra): array
    {
        $values = [];
        for ($at = 0; $at + 4 <= \strlen($extra); $at += 4 + $length) {
            ['id' => $id, 'length' => $length] = unpack('vid/vlength', $extra, $at);
            if ($id === ZipRecords::ZIP64_EXTRA_ID) {
                $values = array_values(unpack('P*', substr($extra, $at + 4, $length)) ?: []);
            }
        }

        foreach (['size', 'compressed', 'local'] as $field) {
            if ($record[$field] === ZipRecords::ZIP64_LIMIT) {
                $record[$field] = array_shift($values) ?? ZipRecords::ZIP64_LIMIT;
            }
        }

        return $record;
    }

    /**
     * Writes one entry, or part of a stored one when the deadline comes first; returns the updated cursor.
     */
    private function extractEntry(string $targetDir, array $record, array $cursor, int $deadlineNs): array
    {
        $target = $targetDir . '/' . $record['path'];
        if ($record['folder']) {
            $this->makeFolder($target);

            return self::next($cursor, $record);
        }

        $dataOffset = $this->dataOffset($record);
        $output     = $this->openTarget($target, $cursor['written']);

        try {
            if ($record['method'] === ZipCompression::STORE) {
                return $this->copyStored($output, $record, $dataOffset, $cursor, $deadlineNs);
            }

            $this->inflate($output, $record, $dataOffset);

            return self::next($cursor, $record);
        } finally {
            FileOps::close($output);
        }
    }

    /**
     * Copies a stored entry in chunks until it is done or the deadline passes, keeping the running CRC in the cursor.
     *
     * @param resource $output
     */
    private function copyStored($output, array $record, int $dataOffset, array $cursor, int $deadlineNs): array
    {
        $crc     = $cursor['written'] === 0 ? hash_init(self::CRC_ALGORITHM) : HashState::import((string) $cursor['crc']);
        $written = $cursor['written'];
        if (!$crc instanceof HashContext) {
            throw $this->damaged('an entry does not match its checksum');
        }

        while ($written < $record['size']) {
            $chunk = $this->read($dataOffset + $written, min(self::CHUNK, $record['size'] - $written));
            hash_update($crc, $chunk);
            FileOps::write($output, $chunk);
            $written += \strlen($chunk);
            if ($written < $record['size'] && hrtime(true) >= $deadlineNs) {
                return ['written' => $written, 'crc' => HashState::export($crc)] + $cursor;
            }
        }

        $this->assertCrc($crc, $record);

        return self::next($cursor, $record);
    }

    /**
     * Inflates a deflated entry in small input pieces, so a zip bomb stops at its declared size instead of filling memory.
     *
     * @param resource $output
     */
    private function inflate($output, array $record, int $dataOffset): void
    {
        $inflate = inflate_init(ZLIB_ENCODING_RAW);
        $crc     = hash_init(self::CRC_ALGORITHM);
        $size    = 0;
        for ($read = 0; $read < $record['compressed']; $read += \strlen($input)) {
            $input = $this->read($dataOffset + $read, min(self::INFLATE_INPUT_CHUNK, $record['compressed'] - $read));
            $bytes = $inflate === false ? false : inflate_add($inflate, $input, ZLIB_SYNC_FLUSH);
            if ($bytes === false) {
                throw $this->damaged('an entry does not match its checksum');
            }

            $size += \strlen($bytes);
            if ($size > $record['size']) {
                throw $this->damaged('an entry is larger than its header says');
            }

            hash_update($crc, $bytes);
            FileOps::write($output, $bytes);
        }

        if ($size !== $record['size']) {
            throw $this->damaged('an entry does not match its checksum');
        }

        $this->assertCrc($crc, $record);
    }

    /**
     * Throws unless the finished CRC-32 equals the central record's.
     */
    private function assertCrc(HashContext $crc, array $record): void
    {
        if (!hash_equals(\sprintf('%08x', $record['crc']), hash_final($crc))) {
            throw $this->damaged('an entry does not match its checksum');
        }
    }

    /**
     * Returns where the entry's data starts, after checking that the local header matches the central record and the data lies before the central directory.
     */
    private function dataOffset(array $record): int
    {
        $local = unpack('Vsignature/vneeded/vflags/vmethod/Vdatetime/Vcrc/Vcompressed/Vsize/vnameLength/vextraLength', $this->read($record['local'], ZipRecords::LOCAL_HEADER_SIZE));
        $name  = $this->read($record['local'] + ZipRecords::LOCAL_HEADER_SIZE, $local['nameLength']);
        if ($local['signature'] !== ZipRecords::SIGNATURE_LOCAL || $local['method'] !== $record['method'] || $name !== $record['rawName']) {
            throw $this->damaged('an entry does not match its header');
        }

        $dataOffset = $record['local'] + ZipRecords::LOCAL_HEADER_SIZE + $local['nameLength'] + $local['extraLength'];
        if ($dataOffset + $record['compressed'] > $this->centralOffset) {
            throw $this->damaged('an entry lies outside the part');
        }

        return $dataOffset;
    }

    /**
     * Creates a folder from the part; a file already in its place makes the part damaged.
     */
    private function makeFolder(string $path): void
    {
        if (is_dir($path)) {
            return;
        }

        if (file_exists($path) || is_link($path) || !@mkdir($path, self::FOLDER_MODE, true)) {
            throw $this->damaged('a file and a folder have the same name');
        }
    }

    /**
     * Opens the target file at the saved length, cutting any unsaved tail; a folder in its place makes the part damaged.
     *
     * @return resource
     */
    private function openTarget(string $path, int $written)
    {
        $this->makeFolder(\dirname($path));
        if (is_dir($path) || is_link($path)) {
            throw $this->damaged('a file and a folder have the same name');
        }

        $handle = FileOps::open($path, 'cb');
        FileOps::truncate($handle, $written);
        FileOps::seek($handle, $written);

        return $handle;
    }

    /**
     * Reads exactly $length bytes at an offset of the part, or throws DamagedPart.
     */
    private function read(int $offset, int $length): string
    {
        return self::readAt($this->handle, $offset, $length, $this->file);
    }

    /**
     * Reads exactly $length bytes at an offset, or throws DamagedPart for a short part.
     *
     * @param resource $handle
     */
    private static function readAt($handle, int $offset, int $length, string $file): string
    {
        if ($length === 0) {
            return '';
        }

        $bytes = fseek($handle, $offset) === 0 ? stream_get_contents($handle, $length) : false;
        if (!\is_string($bytes) || \strlen($bytes) !== $length) {
            throw DamagedPart::in($file, 'the part is too short');
        }

        return $bytes;
    }

    /**
     * Returns the cursor moved past one entry.
     */
    private static function next(array $cursor, array $record): array
    {
        return ['offset' => $cursor['offset'] + $record['length'], 'entry' => $cursor['entry'] + 1, 'written' => 0, 'crc' => null] + $cursor;
    }

    /**
     * Returns the damaged-part error for this part.
     */
    private function damaged(string $reason): DamagedPart
    {
        return DamagedPart::in($this->file, $reason);
    }
}
