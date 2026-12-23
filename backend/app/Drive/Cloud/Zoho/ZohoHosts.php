<?php

namespace BitApps\FM\Drive\Cloud\Zoho;

\defined('ABSPATH') || exit();

use InvalidArgumentException;

/**
 * Zoho's fixed hosts per data center; a host from a callback or a token answer is used only when it is in this list.
 */
final class ZohoHosts
{
    private const ACCOUNTS = 0;

    private const API = 1;

    private const DOWNLOAD = 2;

    private const DATA_CENTERS = [
        'US' => ['accounts.zoho.com', 'www.zohoapis.com', 'download.zoho.com'],
        'EU' => ['accounts.zoho.eu', 'www.zohoapis.eu', 'download.zoho.eu'],
        'IN' => ['accounts.zoho.in', 'www.zohoapis.in', 'download.zoho.in'],
        'AU' => ['accounts.zoho.com.au', 'www.zohoapis.com.au', 'download.zoho.com.au'],
        'JP' => ['accounts.zoho.jp', 'www.zohoapis.jp', 'download.zoho.jp'],
        'CA' => ['accounts.zohocloud.ca', 'www.zohoapis.ca', 'download.zohocloud.ca'],
        'SA' => ['accounts.zoho.sa', 'www.zohoapis.sa', 'files.zoho.sa'],
        'UK' => ['accounts.zoho.uk', 'www.zohoapis.uk', 'download.zoho.uk'],
    ];

    /**
     * Returns the data center codes, in the order the form lists them.
     *
     * @return string[]
     */
    public static function dataCenters(): array
    {
        return array_keys(self::DATA_CENTERS);
    }

    /**
     * Returns the accounts host of a data center; throws for an unknown one.
     */
    public static function accountsHost(string $dataCenter): string
    {
        return self::host($dataCenter, self::ACCOUNTS);
    }

    /**
     * Returns the download host of a data center; throws for an unknown one.
     */
    public static function downloadHost(string $dataCenter): string
    {
        return self::host($dataCenter, self::DOWNLOAD);
    }

    /**
     * Returns the data center of an accounts server URL (https://<accounts host>, exactly), or null.
     */
    public static function dataCenterOfAccountsServer(string $server): ?string
    {
        return self::dataCenterOf(self::ACCOUNTS, $server);
    }

    /**
     * Returns the data center of an API host name, or null.
     */
    public static function dataCenterOfApiHost(string $host): ?string
    {
        return self::dataCenterOf(self::API, 'https://' . $host);
    }

    /**
     * Returns the API host when a token answer's api_domain is exactly the data center's API URL, or null.
     */
    public static function apiHostOfDomain(string $dataCenter, string $apiDomain): ?string
    {
        return self::dataCenterOf(self::API, $apiDomain) === $dataCenter ? self::host($dataCenter, self::API) : null;
    }

    /**
     * Returns one host of a data center; throws for an unknown data center.
     */
    private static function host(string $dataCenter, int $kind): string
    {
        if (!isset(self::DATA_CENTERS[$dataCenter])) {
            throw new InvalidArgumentException('Please pick the Zoho data center.');
        }

        return self::DATA_CENTERS[$dataCenter][$kind];
    }

    /**
     * Returns the data center whose host of this kind makes exactly this https URL, or null.
     */
    private static function dataCenterOf(int $kind, string $url): ?string
    {
        foreach (self::DATA_CENTERS as $dataCenter => $hosts) {
            if ($url === 'https://' . $hosts[$kind]) {
                return $dataCenter;
            }
        }

        return null;
    }
}
