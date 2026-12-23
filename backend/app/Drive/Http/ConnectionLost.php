<?php

namespace BitApps\FM\Drive\Http;

\defined('ABSPATH') || exit();

/**
 * The connection closed before the whole answer arrived; asking again may work.
 */
final class ConnectionLost extends StorageException
{
}
