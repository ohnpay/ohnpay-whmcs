<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

/**
 * The addon's page in the admin area. WHMCS has checked already that the admin
 * is signed in and that their role may open it.
 */
final class AdminPage
{
    public const CONNECT = 'connect';
    public const CHECK = 'check';
    public const DISCONNECT = 'disconnect';
    public const PASTE = 'paste';
    public const SETTLE = 'settle';

    /** The return from OhnPay, in the URL. */
    private const CONNECTED = 'connected';

    private const SESSION = 'ohnpay_connect';

    /** Success unless listed here. */
    private const NOTICE_STYLES = [
        Connection::CONNECTED_OLD_KEY_LEFT => 'warning',
        Connection::DENIED => 'info',
        Connection::STALE => 'danger',
        Connection::FAILED => 'danger',
        Connection::NOT_SAVED => 'danger',
        Connection::KEY_REFUSED => 'warning',
        Connection::STILL_CONNECTED => 'danger',
        Connection::KEYS_REMOVED => 'warning',
        'notice_bad_key' => 'danger',
        'notice_no_keys' => 'info',
    ];

    /**
     * Do what the request asks. Each ends in a redirect, so reloading the page
     * repeats nothing.
     *
     * @param array<mixed> $get
     * @param array<mixed> $post
     * @param array<mixed> $session The admin's session, where this keeps what must stay on the server.
     * @param string $pageUrl The full URL of this page, as the admin's browser has it.
     *
     * @return string|null Where to go next, or null to show the page.
     */
    public static function act(array $get, array $post, array &$session, string $pageUrl): ?string
    {
        if (($get['action'] ?? null) === self::CONNECTED) {
            return self::finish($get, $session, $pageUrl);
        }
        if ($post === []) {
            return null;
        }

        $token = $post['ohnpay_token'] ?? null;
        if (!is_string($token) || !hash_equals(self::formToken($session), $token)) {
            return $pageUrl;
        }

        $button = $post['button'] ?? null;
        if ($button === self::SETTLE) {
            Attempts::settle((int) ($post['payment'] ?? 0));

            return $pageUrl;
        }

        $mode = $post['mode'] ?? null;
        if (!in_array($mode, Settings::MODES, true)) {
            return $pageUrl;
        }

        // Whatever the button does, also when its answer is lost, the page asks OhnPay again.
        Api::forgetCheck($mode);
        switch ($button) {
            case self::CONNECT:
                if (Site::connectProblem($mode, $pageUrl) !== null) {
                    return $pageUrl;
                }
                $pending = Connection::start($mode, $pageUrl . '&action=' . self::CONNECTED . '&mode=' . $mode);
                $session[self::SESSION]['pending'][$mode] = $pending;

                return $pending['url'];
            case self::DISCONNECT:
                self::keepNotice($session, Connection::disconnect($mode), $mode);
                break;
            case self::PASTE:
                self::keepNotice($session, self::paste($mode, $post), $mode);
                break;
        }

        return $pageUrl;
    }

    /** @param array<mixed> $session */
    public static function html(array &$session, string $pageUrl): string
    {
        return self::takeNotice($session)
            . StatusPanel::html($pageUrl, self::formToken($session));
    }

    /**
     * The `state` kept in this session stands in for the form's token.
     *
     * @param array<mixed> $get
     * @param array<mixed> $session
     */
    private static function finish(array $get, array &$session, string $pageUrl): string
    {
        $mode = $get['mode'] ?? null;
        if (in_array($mode, Settings::MODES, true)) {
            $pending = $session[self::SESSION]['pending'][$mode] ?? [];
            unset($session[self::SESSION]['pending'][$mode]);

            self::keepNotice($session, Connection::finish($mode, $get, $pending), $mode);
            Api::forgetCheck($mode);
        }

        return $pageUrl;
    }

    /**
     * Keep keys typed by hand; an empty field keeps the saved one.
     *
     * @param array<mixed> $post
     */
    private static function paste(string $mode, array $post): string
    {
        // A connected mode has no such form.
        if (Credentials::isConnected($mode)) {
            return 'notice_bad_key';
        }

        $values = [];
        foreach ([Credentials::API_KEY, Credentials::SECRET_KEY, Credentials::WEBHOOK_SECRET] as $name) {
            $value = is_string($post[$name] ?? null) ? trim($post[$name]) : '';
            if ($value === '') {
                continue;
            }

            $isValid = preg_match('/^[\x21-\x7e]{1,255}$/D', $value) === 1
                && ($name !== Credentials::API_KEY || strpos($value, $mode . '_') === 0);
            if (!$isValid) {
                return 'notice_bad_key';
            }
            $values[$name] = $value;
        }

        if ($values === []) {
            return 'notice_no_keys';
        }
        Credentials::paste($mode, $values);

        return 'notice_keys_saved';
    }

    /** @param array<mixed> $session */
    private static function formToken(array &$session): string
    {
        $session[self::SESSION]['token'] = $session[self::SESSION]['token'] ?? bin2hex(random_bytes(16));

        return $session[self::SESSION]['token'];
    }

    /** @param array<mixed> $session */
    private static function keepNotice(array &$session, string $notice, string $mode): void
    {
        $session[self::SESSION]['notice'] = [$notice, $mode];
    }

    /** @param array<mixed> $session */
    private static function takeNotice(array &$session): string
    {
        $kept = $session[self::SESSION]['notice'] ?? null;
        unset($session[self::SESSION]['notice']);
        if ($kept === null) {
            return '';
        }

        [$notice, $mode] = $kept;
        $style = self::NOTICE_STYLES[$notice] ?? 'success';

        return '<div class="alert alert-' . $style . '" role="' . ($style === 'danger' ? 'alert' : 'status') . '">'
            . Text::escape(Text::get($notice, Settings::label($mode))) . '</div>';
    }
}
