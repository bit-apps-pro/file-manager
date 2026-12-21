<?php

namespace BitApps\FM\Drive\Http;

\defined('ABSPATH') || exit();

/**
 * Refuses storage URLs that are not https (unless allowed) or that resolve to link-local or cloud metadata addresses.
 */
final class EndpointGuard
{
    private const BLOCKED_RANGES = ['169.254.0.0/16', 'fe80::/10', 'fd00:ec2::254/128'];

    private const V4_MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xFF\xFF";

    private bool $allowInsecure;

    /**
     * @var callable(string): string[]
     */
    private $resolver;

    /**
     * @var array<string, true> hosts that already passed in this request
     */
    private array $allowedHosts = [];

    /**
     * Uses the resolver (host to IP list) to check hosts; the default asks DNS for A and AAAA records.
     */
    public function __construct(bool $allowInsecure = false, ?callable $resolver = null)
    {
        $this->allowInsecure = $allowInsecure;
        $this->resolver      = $resolver ?? [self::class, 'resolve'];
    }

    /**
     * Throws StorageException when the URL may not be used.
     */
    public function check(string $url): void
    {
        $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
        $host   = trim((string) wp_parse_url($url, PHP_URL_HOST), '[]');

        if ($scheme !== 'https' && !($scheme === 'http' && $this->allowInsecure)) {
            throw new StorageException('The storage address must start with https://.');
        }

        if (!isset($this->allowedHosts[$host])) {
            $this->checkHost($host);
            $this->allowedHosts[$host] = true;
        }
    }

    /**
     * Throws StorageException when the host does not resolve or any of its addresses is blocked.
     */
    private function checkHost(string $host): void
    {
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($host === '' ? [] : ($this->resolver)($host));
        if ($ips === []) {
            throw new StorageException('The storage address cannot be found.');
        }

        foreach ($ips as $ip) {
            if (self::isBlocked($ip)) {
                throw new StorageException('This storage address is not allowed.');
            }
        }
    }

    /**
     * Returns the IPv4 and IPv6 addresses of a host.
     *
     * @return string[]
     */
    private static function resolve(string $host): array
    {
        $v4 = gethostbynamel($host) ?: [];
        $v6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');

        return array_merge($v4, $v6);
    }

    /**
     * Tells whether the address is in a blocked range.
     */
    private static function isBlocked(string $ip): bool
    {
        foreach (self::BLOCKED_RANGES as $range) {
            if (self::inRange($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the binary address, with an IPv4-mapped IPv6 address turned into its IPv4 form, or false.
     *
     * @return false|string
     */
    private static function packed(string $ip)
    {
        $packed = @inet_pton($ip);
        if (\is_string($packed) && strpos($packed, self::V4_MAPPED_PREFIX) === 0) {
            return substr($packed, \strlen(self::V4_MAPPED_PREFIX));
        }

        return $packed;
    }

    /**
     * Tells whether the address is inside the CIDR range (both of the same IP family).
     */
    private static function inRange(string $ip, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $address          = self::packed($ip);
        $base             = self::packed($network);
        if ($address === false || $base === false || \strlen($address) !== \strlen($base)) {
            return false;
        }

        $bytes = intdiv((int) $bits, 8);
        $rest  = (int) $bits % 8;
        if (substr($address, 0, $bytes) !== substr($base, 0, $bytes)) {
            return false;
        }

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (\ord($address[$bytes]) & $mask) === (\ord($base[$bytes]) & $mask);
    }
}
