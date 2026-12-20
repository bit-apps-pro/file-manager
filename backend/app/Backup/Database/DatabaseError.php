<?php

namespace BitApps\FM\Backup\Database;

use RuntimeException;

\defined('ABSPATH') || exit();

/**
 * A database statement failed; the code is the MySQL error number (0 when unknown) and the message is the server's text, never shown.
 */
class DatabaseError extends RuntimeException
{
}
