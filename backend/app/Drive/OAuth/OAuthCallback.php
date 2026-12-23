<?php

namespace BitApps\FM\Drive\OAuth;

\defined('ABSPATH') || exit();

use BitApps\FM\Config;
use BitApps\FM\Drive\Access\DriveAccess;
use BitApps\FM\Vendor\BitApps\WPKit\Utils\Capabilities;
use RuntimeException;

/**
 * The sign-in callback on admin-post.php: finishes the sign-in, then sends the admin to the Drives screen with a result code.
 */
final class OAuthCallback
{
    private const QUERY_FIELDS = ['state', 'code', 'error', 'accounts-server', 'location'];

    private const FORBIDDEN = 'forbidden';

    private const FAILED = 'failed';

    private OAuthFlow $flow;

    private string $screenUrl;

    /**
     * Uses the sign-in flow and the URL of the Drives screen.
     */
    public function __construct(OAuthFlow $flow, string $screenUrl)
    {
        $this->flow      = $flow;
        $this->screenUrl = $screenUrl;
    }

    /**
     * Hooks the callback onto admin-post.php without an action, which WordPress runs for signed-in users only.
     */
    public static function register(): void
    {
        add_action('admin_post', [self::class, 'handleRequest']);
    }

    /**
     * Handles a callback whose state belongs to this plugin and leaves every other admin-post request alone.
     */
    public static function handleRequest(): void
    {
        $query = self::cleanQuery($_GET);
        if (!OAuthState::isOurs($query['state'] ?? '')) {
            return;
        }

        $screenUrl = admin_url('admin.php?page=' . Config::SLUG) . '#/drives';
        $canManage = Capabilities::filter(DriveAccess::MANAGE_CAPABILITY, DriveAccess::MANAGE_DEFAULT);
        wp_safe_redirect((new self(OAuthFlow::forSite(), $screenUrl))->redirectFor($query, get_current_user_id(), $canManage));
        exit;
    }

    /**
     * Returns the known callback fields as clean text; every other field is dropped.
     */
    public static function cleanQuery(array $get): array
    {
        $query = [];
        foreach (self::QUERY_FIELDS as $field) {
            if (isset($get[$field]) && \is_string($get[$field])) {
                $query[$field] = sanitize_text_field(wp_unslash($get[$field]));
            }
        }

        return $query;
    }

    /**
     * Finishes the sign-in for a drive manager and returns the Drives screen URL with the result code.
     */
    public function redirectFor(array $query, int $userId, bool $canManage): string
    {
        if (!$canManage) {
            return $this->screen(['signin' => self::FORBIDDEN]);
        }

        try {
            return $this->screen(['signin' => 'ok', 'drive' => $this->flow->finish($query, $userId)]);
        } catch (OAuthError $e) {
            return $this->screen(['signin' => $e->reason()]);
        } catch (RuntimeException $e) {
            return $this->screen(['signin' => self::FAILED]);
        }
    }

    /**
     * Returns the Drives screen URL with the given result fields after its hash route.
     */
    private function screen(array $result): string
    {
        return $this->screenUrl . '?' . http_build_query($result);
    }
}
