<?php

declare(strict_types=1);

/**
 * WordPress functions that the code uses as plain helpers, so tests need no mock for them.
 */

if (!\function_exists('wp_parse_url')) {
    /**
     * Stands in for WordPress's parse_url() wrapper, which gives the same answer on every supported PHP version.
     */
    function wp_parse_url(string $url, int $component = -1)
    {
        return parse_url($url, $component);
    }
}

if (!\function_exists('wp_is_writable')) {
    /**
     * Stands in for WordPress's is_writable() wrapper, which only differs on Windows.
     */
    function wp_is_writable(string $path): bool
    {
        return is_writable($path);
    }
}
