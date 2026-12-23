<?php

namespace BitApps\FM\Drive\OAuth;

\defined('ABSPATH') || exit();

use BitApps\FM\Drive\DriveNotFound;
use BitApps\FM\Drive\DriveRecord;
use BitApps\FM\Drive\DriveStatus;
use BitApps\FM\Drive\DriveTokenStore;
use BitApps\FM\Drive\Http\EndpointGuard;
use BitApps\FM\Drive\Http\HttpTransport;
use BitApps\FM\Drive\Http\WpHttpTransport;
use BitApps\FM\Drive\Service\ServiceDefinition;
use BitApps\FM\Drive\StorageFactory;
use BitApps\FM\Http\Services\ActivityLog;
use InvalidArgumentException;
use RuntimeException;

/**
 * The one sign-in flow of every OAuth service: makes the sign-in URL, then finishes the callback and saves the tokens.
 */
final class OAuthFlow
{
    private const VERIFIER_BYTES = 32;

    private const NOT_SAVED = 'The sign-in could not be saved.';

    private StorageFactory $factory;

    private DriveTokenStore $store;

    private OAuthState $states;

    private HttpTransport $http;

    private string $redirectUrl;

    /**
     * @var callable(): int
     */
    private $clock;

    private ?ActivityLog $log;

    /**
     * Uses the storage factory, the token store, the state store, the HTTP transport, the redirect URL, a clock and the activity log (null logs nothing).
     */
    public function __construct(StorageFactory $factory, DriveTokenStore $store, OAuthState $states, HttpTransport $http, string $redirectUrl, callable $clock, ?ActivityLog $log = null)
    {
        $this->factory     = $factory;
        $this->store       = $store;
        $this->states      = $states;
        $this->http        = $http;
        $this->redirectUrl = $redirectUrl;
        $this->clock       = $clock;
        $this->log         = $log;
    }

    /**
     * Returns the flow of this site; the redirect URL is admin-post.php with no query.
     */
    public static function forSite(): self
    {
        return new self(
            StorageFactory::forSite(),
            DriveTokenStore::forSite(),
            OAuthState::forSite(),
            new WpHttpTransport(new EndpointGuard(false)),
            self::redirectUrl(),
            'time',
            ActivityLog::forSite()
        );
    }

    /**
     * Returns the one redirect URL every service sends the admin back to.
     */
    public static function redirectUrl(): string
    {
        return admin_url('admin-post.php');
    }

    /**
     * Returns the sign-in URL of a saved drive for this admin, with a new state and, when the service uses it, a PKCE challenge.
     */
    public function start(int $driveId, int $userId): string
    {
        $drive    = $this->store->find($driveId);
        $oauth    = $this->definition($drive)->oauth() ?? throw new InvalidArgumentException('This drive does not use a sign-in.');
        $verifier = $oauth->pkce() ? Base64Url::random(self::VERIFIER_BYTES) : null;
        $params   = [
            'response_type' => 'code',
            'client_id'     => (string) ($drive->settings()['clientId'] ?? ''),
            'redirect_uri'  => $this->redirectUrl,
            'scope'         => $oauth->scope(),
            'state'         => $this->states->create($userId, (int) $drive->id(), $verifier),
        ];
        if ($verifier !== null) {
            $params += ['code_challenge' => Base64Url::encode(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256'];
        }

        return $oauth->authorizeUrl($drive->settings()) . '?' . http_build_query($params + $oauth->extraParams(), '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Finishes a sign-in callback for this admin: checks the state, saves the tokens, tests the drive and returns its ID.
     *
     * @throws OAuthError when the state is bad, the sign-in was refused, or the code exchange failed; nothing is saved then
     */
    public function finish(array $query, int $userId): int
    {
        $taken = $this->states->take((string) ($query['state'] ?? ''), $userId) ?? throw OAuthError::badState();
        $drive = $this->savedDrive($taken['driveId']);

        try {
            $status = $this->signIn($drive, $query, $taken['verifier']);
        } catch (RuntimeException $e) {
            $this->log?->record('drive.connect_failed', $drive->service(), $drive->name(), [$e instanceof OAuthError ? $e->getMessage() : self::NOT_SAVED]);

            throw $e;
        }

        $this->log?->record('drive.connect', $drive->service(), $drive->name(), $status === DriveStatus::CONNECTED ? [] : [DriveStatus::TEST_FAILED_NOTE]);

        return $drive->id();
    }

    /**
     * Exchanges the callback's code, saves the tokens, and gives the drive the status of a new connection test, which it returns.
     */
    private function signIn(DriveRecord $drive, array $query, ?string $verifier): string
    {
        $definition = $this->definition($drive);
        $oauth      = $definition->oauth() ?? throw OAuthError::badState();
        if (isset($query['error'])) {
            throw OAuthError::fromCallback((string) $query['error'], $definition->label());
        }

        $answer = (new OAuthClient($oauth, $this->http, $definition->label()))->exchange($drive->settings(), $this->store->open($drive), (string) ($query['code'] ?? ''), $this->redirectUrl, $verifier, $query);
        $this->saveSignIn($drive->id(), OAuthTokens::fromAnswer($answer, ($this->clock)()), $oauth->apiSettings($answer, $query));

        $status = $this->factory->statusAfterTest($this->store->find($drive->id()));
        $this->store->update($drive->id(), static function (DriveRecord $current, array $secrets) use ($status): array {
            return [$current->withStatus($current->status() === DriveStatus::DISABLED ? DriveStatus::DISABLED : $status), $secrets];
        });

        return $status;
    }

    /**
     * Saves the new tokens and the service's API settings, and clears the old reason for a new sign-in.
     */
    private function saveSignIn(int $id, OAuthTokens $tokens, array $apiSettings): void
    {
        $this->store->update($id, static function (DriveRecord $drive, array $secrets) use ($tokens, $apiSettings): array {
            $settings = array_replace(array_diff_key($drive->settings(), ['statusReason' => true]), $apiSettings);

            return [$drive->withSettings($settings), array_replace($secrets, $tokens->toSecrets())];
        });
    }

    /**
     * Returns the drive a state was made for; a drive removed since then makes the state bad.
     */
    private function savedDrive(int $id): DriveRecord
    {
        try {
            return $this->store->find($id);
        } catch (DriveNotFound $e) {
            throw OAuthError::badState();
        }
    }

    /**
     * Returns the service definition of a drive.
     */
    private function definition(DriveRecord $drive): ServiceDefinition
    {
        return $this->factory->services()->get($drive->service());
    }
}
