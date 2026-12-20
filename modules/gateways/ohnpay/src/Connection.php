<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use OhnPay\Client;
use OhnPay\Exception\AuthenticationException;
use OhnPay\Exception\OhnPayException;
use OhnPay\Exception\SiteConnectException;

/**
 * Connects this site to an OhnPay store, one mode at a time, and ends that
 * again. Each step answers with the notice the admin should read, a key of `Text`.
 */
final class Connection
{
    public const CONNECTED = 'notice_connected';
    /** Connected, but a key this site used before may still work. */
    public const CONNECTED_OLD_KEY_LEFT = 'notice_connected_old_key_left';
    public const DENIED = 'notice_denied';
    public const STALE = 'notice_stale';
    public const FAILED = 'notice_failed';
    public const NOT_SAVED = 'notice_not_saved';
    public const DISCONNECTED = 'notice_disconnected';
    /** OhnPay refused the key before it could be disconnected. */
    public const KEY_REFUSED = 'notice_key_refused';
    public const STILL_CONNECTED = 'notice_still_connected';
    public const COPY_REMOVED = 'notice_copy_removed';
    /** Keys typed by hand: deleted here, which does not revoke them. */
    public const KEYS_REMOVED = 'notice_keys_removed';

    /**
     * Begin: what to keep in the admin's session, with the `url` to send them to.
     *
     * @return array{url: string, state: string, codeVerifier: string, returnUrl: string, expiresAt: int}
     */
    public static function start(string $mode, string $returnUrl): array
    {
        return Api::siteConnect($mode)->start([
            'platform' => 'whmcs',
            'siteUrl' => Site::origin(),
            'returnUrl' => $returnUrl,
        ]);
    }

    /**
     * The admin is back from OhnPay: exchange the code for this site's keys.
     *
     * @param array<mixed> $query
     * @param array<mixed> $pending What `start` returned, already gone from the session: a code sent twice ends the connection it made.
     */
    public static function finish(string $mode, array $query, array $pending): string
    {
        try {
            $credentials = Api::siteConnect($mode)->finish($query, $pending);
        } catch (SiteConnectException $error) {
            return self::refusal($error);
        } catch (OhnPayException $error) {
            Log::failure("Could not connect the site in {$mode} mode", $error);

            return self::FAILED;
        }

        // Read before the new keys take their place.
        $wasConnected = Credentials::isConnected($mode);
        $isSameConnection = Credentials::get($mode, Credentials::SITE_CONNECTION_ID) === $credentials['siteConnectionId'];
        $earlier = Credentials::canCall($mode) ? Api::client($mode) : null;

        // `returnUrl` is on the origin the Owner allowed, or OhnPay would not have answered to it.
        if (!Credentials::connect($mode, $credentials, Site::originOf((string) $pending['returnUrl']))) {
            return self::NOT_SAVED;
        }

        // OhnPay ended the earlier key of this same connection by itself.
        if ($earlier === null || $isSameConnection) {
            return self::CONNECTED;
        }
        // Connected to another store before: give that key up, as nobody here holds it any more.
        if ($wasConnected && self::endAtOhnPay($earlier) !== self::STILL_CONNECTED) {
            return self::CONNECTED;
        }

        return self::CONNECTED_OLD_KEY_LEFT;
    }

    /**
     * End this site's connection of a mode. Its keys are deleted here only once
     * they are known to be of no more use at OhnPay.
     */
    public static function disconnect(string $mode): string
    {
        // The real shop still works with these: OhnPay must not hear about it from a copy.
        if (Credentials::isFromAnotherSite($mode)) {
            Credentials::forget($mode);

            return self::COPY_REMOVED;
        }

        if (!Credentials::isConnected($mode)) {
            Credentials::forget($mode);

            return self::KEYS_REMOVED;
        }

        $outcome = self::endAtOhnPay(Api::client($mode));
        if ($outcome !== self::STILL_CONNECTED) {
            Credentials::forget($mode);
        }

        return $outcome;
    }

    private static function endAtOhnPay(Client $client): string
    {
        try {
            $client->siteConnection->disconnect();
        } catch (AuthenticationException $error) {
            Log::failure('The key to disconnect was refused', $error);

            return self::KEY_REFUSED;
        } catch (OhnPayException $error) {
            Log::failure('Could not disconnect the site', $error);

            return self::STILL_CONNECTED;
        }

        return self::DISCONNECTED;
    }

    private static function refusal(SiteConnectException $error): string
    {
        switch ($error->getReason()) {
            case SiteConnectException::ACCESS_DENIED:
                return self::DENIED;
            case SiteConnectException::STATE_MISMATCH:
            case SiteConnectException::EXPIRED:
                return self::STALE;
            default:
                Log::failure('OhnPay\'s answer did not connect the site', $error);

                return self::FAILED;
        }
    }
}
