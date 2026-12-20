<?php

namespace BitApps\FM\Backup\Database;

use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * A row could not be written because a row with the same key is already there.
 */
final class DuplicateRow extends RuntimeException
{
}
