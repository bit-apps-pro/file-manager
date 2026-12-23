<?php

if (PHP_SAPI !== 'cli' || \defined('ABSPATH')) {
    exit(2);
}

/*
 * Bit File Manager backup decrypt tool.
 *
 * Turns one encrypted backup part (name.zip.enc) back into a normal zip, without WordPress or the plugin.
 * Usage: php bfm-decrypt.php manifest.json part.zip.enc [out.zip]
 * Needs PHP 7.2 or newer with the sodium extension. The passphrase is asked for on the terminal.
 * Exit codes: 0 done, 1 usage, 2 PHP not suitable, 3 wrong passphrase, 4 damaged file, 5 memory limit too low.
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput.OutputNotEscaped -- this tool runs on the command line, without WordPress.

const BFM_MAGIC             = "BFMENC1\n";
const BFM_HEAD_BYTES        = 32;
const BFM_CHUNK             = 1048576;
const BFM_SCHEME            = 'secretstream-xchacha20poly1305';
const BFM_KDF               = 'argon2id13';
const BFM_KEY_CHECK_CONTEXT = 'bit-file-manager:key-check:v1';
const BFM_MIN_OPS           = 1;
const BFM_MAX_OPS           = 10;
const BFM_MIN_MEM           = 8388608;
const BFM_MAX_MEM           = 67108864;
const BFM_SALT_BYTES        = 16;
const BFM_KEY_CHECK_BYTES   = 32;
const BFM_MEMORY_HEADROOM   = 33554432;
const BFM_EXIT_USAGE        = 1;
const BFM_EXIT_PHP          = 2;
const BFM_EXIT_WRONG        = 3;
const BFM_EXIT_DAMAGED      = 4;
const BFM_EXIT_MEMORY       = 5;

/**
 * Prints the message on the error output and ends with the exit code.
 */
function bfm_fail(int $code, string $message)
{
    fwrite(STDERR, $message . PHP_EOL);
    exit($code);
}

/**
 * Ends unless this PHP can decrypt: version 7.2 or newer with the sodium extension.
 */
function bfm_check_php()
{
    if (PHP_VERSION_ID < 70200 || !\extension_loaded('sodium')) {
        bfm_fail(BFM_EXIT_PHP, 'This tool needs PHP 7.2 or newer with the sodium extension.');
    }
}

/**
 * Returns the manifest path, the part path and the output path from the command line, or ends with the usage.
 */
function bfm_paths(array $argv): array
{
    if (\count($argv) < 3 || \count($argv) > 4) {
        bfm_fail(BFM_EXIT_USAGE, 'Usage: php bfm-decrypt.php manifest.json part.zip.enc [out.zip]');
    }

    $out = isset($argv[3]) ? $argv[3] : preg_replace('/\.enc$/', '', $argv[2]);
    if ($out === $argv[2]) {
        bfm_fail(BFM_EXIT_USAGE, 'The part name does not end in .enc. Give the output name as the third argument.');
    }

    if (file_exists($out)) {
        bfm_fail(BFM_EXIT_USAGE, 'The output file ' . $out . ' already exists. Move it away or give another name.');
    }

    return [$argv[1], $argv[2], $out];
}

/**
 * Returns the base64 value decoded, or null when it is not base64 of exactly $bytes bytes.
 *
 * @param mixed $value
 */
function bfm_decoded($value, int $bytes)
{
    $decoded = \is_string($value) ? base64_decode($value, true) : false;

    return \is_string($decoded) && \strlen($decoded) === $bytes ? $decoded : null;
}

/**
 * Tells whether the value is a whole number in the range.
 *
 * @param mixed $value
 */
function bfm_in_range($value, int $min, int $max): bool
{
    return \is_int($value) && $value >= $min && $value <= $max;
}

/**
 * Reads the encryption block of the manifest and returns salt, ops, mem and key check, or ends when it is not allowed.
 */
function bfm_key_params(string $manifestPath): array
{
    $manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;
    if (!\is_array($manifest) || ($manifest['encrypted'] ?? false) !== true || !\is_array($manifest['encryption'] ?? null)) {
        bfm_fail(BFM_EXIT_DAMAGED, 'This is not the manifest of an encrypted backup.');
    }

    $block    = $manifest['encryption'];
    $salt     = bfm_decoded($block['salt'] ?? null, BFM_SALT_BYTES);
    $keyCheck = bfm_decoded($block['keyCheck'] ?? null, BFM_KEY_CHECK_BYTES);
    $valid    = $salt !== null && $keyCheck !== null
                               && ($block['scheme'] ?? null) === BFM_SCHEME
                               && ($block['kdf'] ?? null)    === BFM_KDF
                               && ($block['chunk'] ?? null)  === BFM_CHUNK
                               && bfm_in_range($block['ops'] ?? null, BFM_MIN_OPS, BFM_MAX_OPS)
                               && bfm_in_range($block['mem'] ?? null, BFM_MIN_MEM, BFM_MAX_MEM);
    if (!$valid) {
        bfm_fail(BFM_EXIT_DAMAGED, 'The manifest is damaged.');
    }

    return [$salt, $block['ops'], $block['mem'], $keyCheck];
}

/**
 * Returns PHP's memory limit in bytes, or -1 when there is none.
 */
function bfm_memory_limit(): int
{
    $limit = trim((string) \ini_get('memory_limit'));
    if ($limit === '' || $limit === '-1') {
        return -1;
    }

    $units = ['k' => 1024, 'm' => 1048576, 'g' => 1073741824];
    $unit  = strtolower(substr($limit, -1));

    return isset($units[$unit]) ? (int) substr($limit, 0, -1) * $units[$unit] : (int) $limit;
}

/**
 * Ends with a hint when the memory limit leaves no room for the key derivation.
 */
function bfm_check_memory(int $mem)
{
    $needed = $mem + BFM_MEMORY_HEADROOM;
    $limit  = bfm_memory_limit();
    if ($limit !== -1 && $limit < $needed) {
        $megabytes = (int) ceil($needed / 1048576);
        bfm_fail(BFM_EXIT_MEMORY, 'PHP\'s memory limit is too low. Run it as: php -d memory_limit=' . $megabytes . 'M bfm-decrypt.php ...');
    }
}

/**
 * Reads the passphrase: from the terminal without showing it, or else one line from the input; only the line ending is removed.
 */
function bfm_read_passphrase(): string
{
    $terminal = \function_exists('stream_isatty') && stream_isatty(STDIN);
    $hide     = $terminal                         && DIRECTORY_SEPARATOR === '/';
    if ($terminal) {
        fwrite(STDERR, $hide ? 'Passphrase: ' : 'Passphrase (it will show as you type): ');
    }

    if ($hide) {
        shell_exec('stty -echo');
    }

    $line = fgets(STDIN);
    if ($hide) {
        shell_exec('stty echo');
        fwrite(STDERR, PHP_EOL);
    }

    return preg_replace('/\r?\n$/', '', $line === false ? '' : $line);
}

/**
 * Returns the backup key for the passphrase, or ends when it does not match the manifest's key check.
 */
function bfm_key(string $passphrase, array $params): string
{
    list($salt, $ops, $mem, $keyCheck) = $params;
    $key                               = sodium_crypto_pwhash(32, $passphrase, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    if (!hash_equals($keyCheck, sodium_crypto_generichash(BFM_KEY_CHECK_CONTEXT, $key, BFM_KEY_CHECK_BYTES))) {
        bfm_fail(BFM_EXIT_WRONG, 'The passphrase is wrong.');
    }

    return $key;
}

/**
 * Reads up to $length bytes, fewer only at the end of the file.
 *
 * @param mixed $in
 */
function bfm_read($in, int $length): string
{
    $data = '';
    while (\strlen($data) < $length && !feof($in)) {
        $part = fread($in, $length - \strlen($data));
        if ($part === false || $part === '') {
            break;
        }

        $data .= $part;
    }

    return $data;
}

/**
 * Deletes the unfinished output file and ends with exit code 1, for a write that failed (often a full disk).
 */
function bfm_fail_output(string $outPath)
{
    unlink($outPath);
    bfm_fail(BFM_EXIT_USAGE, 'The output file ' . $outPath . ' could not be written. Is the disk full? Nothing was written.');
}

/**
 * Writes the bytes to the output file whole, or deletes the output and ends.
 *
 * @param mixed $out
 */
function bfm_write($out, string $bytes, string $outPath)
{
    if (fwrite($out, $bytes) !== \strlen($bytes)) {
        fclose($out);
        bfm_fail_output($outPath);
    }
}

/**
 * Decrypts the part into the output file chunk by chunk; returns null when done or the reason the part is damaged.
 *
 * @param mixed $in
 * @param mixed $out
 */
function bfm_decrypt($in, $out, string $outPath, string $key)
{
    $head = bfm_read($in, BFM_HEAD_BYTES);
    if (\strlen($head) !== BFM_HEAD_BYTES || strpos($head, BFM_MAGIC) !== 0) {
        return 'it does not start like an encrypted backup part';
    }

    $stream   = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($head, \strlen(BFM_MAGIC)), $key);
    $sealed   = BFM_CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
    $finished = false;
    for ($index = 0; ($chunk = bfm_read($in, $sealed)) !== ''; ++$index) {
        if ($finished) {
            return 'there is data after the end';
        }

        $result = sodium_crypto_secretstream_xchacha20poly1305_pull($stream, $chunk, "\0\0\0\0" . pack('N', $index));
        if ($result === false) {
            return 'a piece does not decrypt';
        }

        bfm_write($out, $result[0], $outPath);
        $finished = $result[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
    }

    return $finished ? null : 'the file ends too early';
}

/**
 * Decrypts one part named on the command line into a normal zip.
 */
function bfm_main(array $argv)
{
    bfm_check_php();
    list($manifestPath, $partPath, $outPath) = bfm_paths($argv);
    $params                                  = bfm_key_params($manifestPath);
    bfm_check_memory($params[2]);
    $in = is_file($partPath) ? fopen($partPath, 'rb') : false;
    if ($in === false) {
        bfm_fail(BFM_EXIT_USAGE, 'The part file ' . $partPath . ' cannot be read.');
    }

    $key = bfm_key(bfm_read_passphrase(), $params);
    $out = fopen($outPath, 'xb');
    if ($out === false) {
        bfm_fail(BFM_EXIT_USAGE, 'The output file ' . $outPath . ' cannot be made.');
    }

    $damage = bfm_decrypt($in, $out, $outPath, $key);
    fclose($in);
    if (!fclose($out)) {
        bfm_fail_output($outPath);
    }

    if ($damage !== null) {
        unlink($outPath);
        bfm_fail(BFM_EXIT_DAMAGED, 'The part ' . $partPath . ' is damaged: ' . $damage . '. Nothing was written.');
    }

    fwrite(STDERR, 'Done: ' . $outPath . PHP_EOL);
}

bfm_main($argv);
