<?php

namespace BitApps\FM\Providers\FileManager\Zip;

use BitApps\FM\Providers\AccessControlProvider;
use BitApps\FM\Providers\FileManager\LocalFileSystemDriver;
use elFinder;
use elFinderVolumeDriver;

\defined('ABSPATH') || exit();

/**
 * Turns the targets of a folder download (elFinder hashes) into a zip source, using only the user's own volumes and rules.
 */
final class ZipSourceScanner implements ZipTargetScanner
{
    private const PERMISSION_COMMAND = 'zipdl';

    private const VOLUME_COMMANDS = ['download', 'zipdl'];

    private const NAME_SEPARATOR = '/';

    private const NAME_REPLACEMENT = '_';

    private const NUMBERED_NAME = '/^(.+?)((?:\.[^.]*)?)$/s';

    private elFinder $finder;

    private AccessControlProvider $accessControl;

    /**
     * Takes the elFinder instance built from the user's connector options, so per-role and per-user roots apply.
     */
    public function __construct(elFinder $finder, AccessControlProvider $accessControl)
    {
        $this->finder        = $finder;
        $this->accessControl = $accessControl;
    }

    /**
     * Checks the targets and returns their zip source; folders are walked only when the source is iterated.
     *
     * @param array $hashes   elFinder hashes from the request (folders and/or files)
     * @param int   $maxBytes total size limit for the walk; 0 means no limit
     *
     * @throws ZipSourceException
     */
    public function scan(array $hashes, int $maxBytes = 0): ZipSource
    {
        $hashes = self::cleanHashes($hashes);
        $volume = $this->sharedVolume($hashes);
        $this->assertMayDownload($volume, $hashes);

        return new ZipSource($volume, $this->targetEntries($volume, $hashes), $maxBytes);
    }

    /**
     * Returns the unique hashes; refuses an empty list or any item that is not a non-empty string.
     */
    private static function cleanHashes(array $hashes): array
    {
        foreach ($hashes as $hash) {
            if (!\is_string($hash) || $hash === '') {
                throw new ZipSourceException(ZipSourceException::NOT_FOUND);
            }
        }

        if ($hashes === []) {
            throw new ZipSourceException(ZipSourceException::NOT_FOUND);
        }

        return array_values(array_unique($hashes));
    }

    /**
     * Returns the one volume that holds every target; it must use the plugin's local driver.
     */
    private function sharedVolume(array $hashes): LocalFileSystemDriver
    {
        $volumes = [];
        foreach ($hashes as $hash) {
            $volume = $this->finder->getVolume($hash);
            if (!$volume instanceof elFinderVolumeDriver) {
                throw new ZipSourceException(ZipSourceException::NOT_FOUND);
            }

            $volumes[$volume->id()] = $volume;
        }

        if (\count($volumes) > 1) {
            throw new ZipSourceException(ZipSourceException::MIXED_VOLUMES);
        }

        $volume = reset($volumes);
        if (!$volume instanceof LocalFileSystemDriver) {
            throw new ZipSourceException(ZipSourceException::NOT_SUPPORTED);
        }

        return $volume;
    }

    /**
     * Runs the connector's own zipdl (download) permission check, then the volume's disabled commands.
     */
    private function assertMayDownload(LocalFileSystemDriver $volume, array $hashes): void
    {
        $denied = $this->accessControl->checkPermission(self::PERMISSION_COMMAND, ['targets' => $hashes], $this->finder);
        if (\is_array($denied) && !empty($denied['preventexec'])) {
            throw new ZipSourceException(ZipSourceException::NO_PERMISSION, (string) ($denied['results']['error'] ?? ''));
        }

        foreach (self::VOLUME_COMMANDS as $command) {
            if ($volume->commandDisabled($command)) {
                throw new ZipSourceException(ZipSourceException::NO_PERMISSION);
            }
        }
    }

    /**
     * Builds the top-level entries; every target must be readable, visible, and a plain file or folder.
     *
     * @return ZipSourceEntry[]
     */
    private function targetEntries(LocalFileSystemDriver $volume, array $hashes): array
    {
        $rootPath = $volume->getPath($volume->root());
        $entries  = [];
        $taken    = [];
        foreach ($hashes as $hash) {
            $path = $volume->getPath($hash);
            $stat = $volume->file($hash);
            if (!\is_array($stat) || !ZipSource::isIncluded($stat) || !self::isPlainItem($path, $rootPath)) {
                throw new ZipSourceException(ZipSourceException::NOT_FOUND);
            }

            $name         = self::uniqueName(str_replace(self::NAME_SEPARATOR, self::NAME_REPLACEMENT, $stat['name']), $taken);
            $taken[$name] = true;
            $entries[]    = ZipSource::entryFromStat($name, $path, $stat);
        }

        return $entries;
    }

    /**
     * Tells whether a target is a regular file or folder and not a link; the volume root itself may be a link.
     */
    private static function isPlainItem(string $path, string $rootPath): bool
    {
        return ($path === $rootPath || !is_link($path)) && (is_file($path) || is_dir($path));
    }

    /**
     * Numbers a top-level name ("a (2).txt") when another target already uses it, as search results can share names.
     */
    private static function uniqueName(string $name, array $taken): string
    {
        $candidate = $name;
        for ($number = 2; isset($taken[$candidate]); ++$number) {
            $candidate = preg_replace(self::NUMBERED_NAME, '$1 (' . $number . ')$2', $name);
        }

        return $candidate;
    }
}
