<?php

namespace BitApps\FM\Drive\OAuth;

\defined('ABSPATH') || exit();

/**
 * The sign-in state: random, one use, bound to the admin and the drive, kept server-side for 10 minutes.
 */
final class OAuthState
{
    public const PREFIX = 'bfm1.';

    private const LIFETIME_SECONDS = 600;

    private const RANDOM_BYTES = 32;

    private const KEY_PREFIX = 'bitapps_fm_oauth_';

    private const PATTERN = '/^bfm1\.[A-Za-z0-9_-]{43}$/';

    /**
     * @var callable(): int
     */
    private $clock;

    /**
     * Uses a clock that returns the time in Unix seconds.
     */
    public function __construct(callable $clock)
    {
        $this->clock = $clock;
    }

    /**
     * Returns the state store of this site.
     */
    public static function forSite(): self
    {
        return new self('time');
    }

    /**
     * Tells whether a callback's state belongs to this plugin.
     */
    public static function isOurs(string $state): bool
    {
        return str_starts_with($state, self::PREFIX);
    }

    /**
     * Makes and stores a new state for this admin and drive, with the PKCE verifier when there is one.
     */
    public function create(int $userId, int $driveId, ?string $verifier): string
    {
        $state = self::PREFIX . Base64Url::random(self::RANDOM_BYTES);
        $data  = ['userId' => $userId, 'driveId' => $driveId, 'verifier' => $verifier, 'expiresAt' => ($this->clock)() + self::LIFETIME_SECONDS];
        set_transient(self::key($state), $data, self::LIFETIME_SECONDS);

        return $state;
    }

    /**
     * Uses up a state and returns its drive ID and verifier; null when unknown, used, expired or made for another user.
     *
     * @return null|array{driveId: int, verifier: ?string}
     */
    public function take(string $state, int $userId): ?array
    {
        if (!preg_match(self::PATTERN, $state)) {
            return null;
        }

        $key  = self::key($state);
        $data = get_transient($key);
        delete_transient($key);

        if (!\is_array($data) || ($data['userId'] ?? null) !== $userId || ($data['expiresAt'] ?? 0) < ($this->clock)()) {
            return null;
        }

        return ['driveId' => (int) $data['driveId'], 'verifier' => $data['verifier'] ?? null];
    }

    /**
     * Returns the transient name of a state; only its hash is stored, never the state itself.
     */
    private static function key(string $state): string
    {
        return self::KEY_PREFIX . hash('sha256', $state);
    }
}
