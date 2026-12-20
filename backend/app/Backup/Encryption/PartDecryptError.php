<?php

namespace BitApps\FM\Backup\Encryption;

use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * An encrypted backup part that cannot be decrypted; the message is the plain reason.
 */
final class PartDecryptError extends RuntimeException
{
}
