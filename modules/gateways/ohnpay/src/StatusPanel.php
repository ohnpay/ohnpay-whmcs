<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

/**
 * The addon's page: what a person must look at, and for each mode whether this
 * site is connected, whether the store can take money and whether webhooks
 * arrive. Every state is written out, never shown by colour alone.
 */
final class StatusPanel
{
    private const GOOD = 'success';
    private const BAD = 'danger';
    private const UNKNOWN = 'default';

    private const ATTENTION_SHOWN = 50;

    /** Bootstrap 3 takes the arrow away, and then nothing says that it opens. */
    private const SUMMARY_STYLE = 'display:list-item;cursor:pointer';

    /** Pay options with a name of their own. OhnPay adds new ones without notice, and those keep their code. */
    private const NAMED_OPTIONS = [
        'SLIP',
        'PROMPTPAY_QR',
        'TRUEMONEY_WALLET',
        'CARD',
        'CARD_INSTALLMENTS',
        'E_WALLET',
        'MOBILE_BANKING',
        'BUY_NOW_PAY_LATER',
    ];

    private string $pageUrl;

    private string $token;

    private function __construct(string $pageUrl, string $token)
    {
        $this->pageUrl = $pageUrl;
        $this->token = $token;
    }

    public static function html(string $pageUrl, string $token): string
    {
        $panel = new self($pageUrl, $token);

        return $panel->gatewayProblem()
            . $panel->attention()
            . '<div class="row">' . $panel->mode(Settings::LIVE) . $panel->mode(Settings::TEST) . '</div>';
    }

    /** Why customers do not see the button, instead of leaving the shop to guess. */
    private function gatewayProblem(): string
    {
        $mode = Settings::mode();

        if (!Settings::isGatewayActive()) {
            $problem = Text::get('problem_gateway_off');
        } elseif (!Credentials::canCall($mode)) {
            $problem = Text::get('problem_mode_not_connected', Settings::label($mode));
        } elseif ($mode === Settings::TEST) {
            $problem = Text::get('problem_test_mode');
        } else {
            return '';
        }

        return '<div class="alert alert-warning">' . Text::escape($problem) . '</div>';
    }

    private function attention(): string
    {
        $attempts = Attempts::needingAttention(self::ATTENTION_SHOWN);
        if ($attempts === []) {
            return '';
        }

        $rows = '';
        foreach ($attempts as $attempt) {
            $reason = $attempt->attention ?? Attention::REVIEW;
            $action = $attempt->attention === null
                ? $this->dashboardLink()
                : $this->form(AdminPage::SETTLE, 'btn btn-default btn-sm', Text::get('button_settle'), ['payment' => (string) $attempt->id]);

            $rows .= '<tr><td><a href="invoices.php?action=edit&amp;id=' . $attempt->invoiceId . '">#' . $attempt->invoiceId . '</a></td>'
                . '<td>' . Text::escape(Attention::describe($attempt, $reason)) . '</td><td>' . $action . '</td></tr>';
        }

        return '<div class="panel panel-danger"><div class="panel-heading"><h3 class="panel-title">' . Text::escape(Text::get('attention_title')) . '</h3></div>'
            . '<table class="table"><tbody>' . $rows . '</tbody></table></div>';
    }

    private function mode(string $mode): string
    {
        $isUsed = Settings::isGatewayActive() && Settings::mode() === $mode && Credentials::canCall($mode);

        if (Credentials::isFromAnotherSite($mode)) {
            $body = $this->copy($mode);
        } elseif (Credentials::canCall($mode)) {
            $body = $this->ready($mode);
        } else {
            $body = $this->disconnected($mode);
        }

        return '<section class="col-md-6" data-mode="' . $mode . '"><div class="panel panel-default">'
            . '<div class="panel-heading"><h3 class="panel-title">' . Settings::label($mode)
            . ($isUsed ? ' <span class="label label-info">' . Text::escape(Text::get('mode_in_use')) . '</span>' : '')
            . '</h3></div><div class="panel-body"><p>' . Text::escape(Text::get('mode_about_' . $mode)) . '</p>'
            . $body . $this->manualKeys($mode) . '</div></div></section>';
    }

    /** No keys yet, or not all of those to type by hand. */
    private function disconnected(string $mode): string
    {
        $problem = Site::connectProblem($mode, $this->pageUrl);

        return $this->table($this->row('connection', self::UNKNOWN, 'not_connected', Text::get($problem ?? 'connect_how', Site::origin())))
            . $this->connectButton($mode, 'button_connect', true)
            . (Credentials::has($mode) ? $this->disconnect($mode, 'delete_keys') : '');
    }

    /** Keys of another site: this one was copied or has moved. */
    private function copy(string $mode): string
    {
        $detail = Text::get('copy_detail', Credentials::address($mode));
        $problem = Site::connectProblem($mode, $this->pageUrl);

        return $this->table($this->row('connection', self::BAD, 'copy', $detail . ($problem === null ? '' : ' ' . Text::get($problem, Site::origin()))))
            . $this->connectButton($mode, 'button_connect', true)
            . $this->disconnect($mode, 'delete_copy');
    }

    /** Keys of this site: what OhnPay says about them now. */
    private function ready(string $mode): string
    {
        $check = Api::check($mode);
        $isConnected = Credentials::isConnected($mode);

        return $this->table(
            $this->connectionRow($mode, $check, $isConnected),
            $this->paymentsRow($check['options']),
            $this->webhookRow($mode)
        )
            . $this->form(AdminPage::CHECK, 'btn btn-default', Text::get('button_check'), ['mode' => $mode])
            . $this->connectButton($mode, $isConnected ? 'button_reconnect' : 'button_connect', $check['isRefused'])
            . $this->disconnect($mode, $isConnected ? 'disconnect' : 'delete_keys');
    }

    /** @param array{checkedAt: int, isRefused: bool, options: array<string, mixed>|null} $check */
    private function connectionRow(string $mode, array $check, bool $isConnected): string
    {
        $checked = ' ' . Text::get('checked_at', self::time($check['checkedAt']));

        if ($check['isRefused']) {
            return $this->row('connection', self::BAD, 'key_refused', Text::get('key_refused_detail') . $checked);
        }
        if ($check['options'] === null) {
            return $this->row('connection', self::UNKNOWN, 'cannot_check', Text::get('cannot_check_detail') . $checked);
        }

        return $this->row(
            'connection',
            self::GOOD,
            'working',
            Text::get($isConnected ? 'uses_own_key' : 'uses_typed_keys', Settings::label($mode)) . $checked
        );
    }

    /** @param array<string, mixed>|null $options */
    private function paymentsRow(?array $options): string
    {
        if ($options === null) {
            return $this->row('payments', self::UNKNOWN, 'not_known', Text::get('not_known_detail'));
        }
        if (($options['acceptingOrders'] ?? false) !== true) {
            return $this->row('payments', self::BAD, 'store_closed', Text::get('store_closed_detail'), $this->dashboardLink());
        }

        $methods = array_map(static function (string $option): string {
            return in_array($option, self::NAMED_OPTIONS, true) ? Text::get('option_' . $option) : $option;
        }, array_column($options['payOptions'] ?? [], 'option'));
        if ($methods === []) {
            return $this->row('payments', self::BAD, 'no_way_to_pay', Text::get('no_way_to_pay_detail'), $this->dashboardLink());
        }

        return $this->row('payments', self::GOOD, 'open', Text::get(
            'open_detail',
            implode(', ', $methods),
            number_format((float) $options['limits']['minTotalAmount'], 2),
            number_format((float) $options['limits']['maxTotalAmount'], 2)
        ));
    }

    private function webhookRow(string $mode): string
    {
        $instead = ' ' . Text::get('webhook_instead');

        if (Site::webhookUrl($mode) === null) {
            return $this->row('webhook', self::UNKNOWN, 'webhook_unreachable', Text::get('webhook_unreachable_detail') . $instead);
        }
        if (Credentials::get($mode, Credentials::WEBHOOK_SECRET) === '') {
            return $this->row('webhook', self::BAD, 'webhook_no_secret', Text::get('webhook_no_secret_detail') . $instead);
        }

        $received = WebhookHistory::lastReceived($mode);
        $last = $received === null ? Text::get('webhook_none_detail') : Text::get('webhook_last', self::time($received));

        $refusals = WebhookHistory::refusals($mode);
        if ($refusals['count'] > 0) {
            return $this->row('webhook', self::BAD, 'webhook_refused', $last . ' '
                . Text::get('webhook_refused_detail', $refusals['count'], self::time($refusals['at'])));
        }

        return $received === null
            ? $this->row('webhook', self::UNKNOWN, 'webhook_none', $last)
            : $this->row('webhook', self::GOOD, 'working', $last);
    }

    /**
     * One state. `$label` is a key of `Text` after `state_`.
     *
     * @param string $extraHtml HTML, already escaped.
     */
    private function row(string $id, string $style, string $label, string $detail, string $extraHtml = ''): string
    {
        return '<tr data-row="' . $id . '" data-state="' . $label . '"><th scope="row" style="white-space:nowrap">' . Text::escape(Text::get('row_' . $id)) . '</th>'
            . '<td><span class="label label-' . $style . '">' . Text::escape(Text::get('state_' . $label)) . '</span><br>'
            . Text::escape($detail) . ' ' . $extraHtml . '</td></tr>';
    }

    private function table(string ...$rows): string
    {
        return '<table class="table"><tbody>' . implode('', $rows) . '</tbody></table>';
    }

    /** The connect button, unless OhnPay would refuse this site. */
    private function connectButton(string $mode, string $label, bool $isMain): string
    {
        if (Site::connectProblem($mode, $this->pageUrl) !== null) {
            return '';
        }

        return $this->form(AdminPage::CONNECT, $isMain ? 'btn btn-primary' : 'btn btn-default', Text::get($label), ['mode' => $mode]);
    }

    /** Ending a connection takes two steps: opening this shows what it does, and then the button. */
    private function disconnect(string $mode, string $kind): string
    {
        $open = Credentials::canCall($mode) ? Attempts::countOpen($mode) : 0;

        return '<details style="margin-top:12px"><summary style="' . self::SUMMARY_STYLE . '">' . Text::escape(Text::get('button_' . $kind)) . '…</summary>'
            . '<p>' . Text::escape(Text::get($kind . '_effect')) . '</p>'
            . ($open === 0 ? '' : '<p class="text-danger">' . Text::escape(Text::get('disconnect_open_payments', $open)) . '</p>')
            . $this->form(AdminPage::DISCONNECT, 'btn btn-danger', Text::get('button_' . $kind) . ' (' . Settings::label($mode) . ')', ['mode' => $mode])
            . '</details>';
    }

    /** Fields that say whether a key is saved and never print it. A connected mode has none. */
    private function manualKeys(string $mode): string
    {
        if (Credentials::isConnected($mode)) {
            return '';
        }

        $fields = '';
        foreach ([Credentials::API_KEY, Credentials::SECRET_KEY, Credentials::WEBHOOK_SECRET] as $name) {
            $id = "ohnpay-{$mode}-{$name}";
            $isSaved = Credentials::get($mode, $name) !== '';
            $fields .= '<div class="form-group"><label for="' . $id . '">' . Text::escape(Text::get('field_' . $name)) . '</label>'
                . '<input type="password" class="form-control" autocomplete="new-password" id="' . $id . '" name="' . $name . '" placeholder="'
                . Text::escape($isSaved ? Text::get('field_saved') : '') . '"></div>';
        }

        return '<details style="margin-top:12px"><summary style="' . self::SUMMARY_STYLE . '">' . Text::escape(Text::get('manual_title')) . '</summary>'
            . '<p>' . Text::escape(Text::get('manual_about')) . '</p>'
            . $this->form(AdminPage::PASTE, 'btn btn-default', Text::get('button_save_keys'), ['mode' => $mode], $fields)
            . '</details>';
    }

    /**
     * @param array<string, string> $values
     * @param string $fieldsHtml HTML, already escaped.
     */
    private function form(string $button, string $class, string $label, array $values, string $fieldsHtml = ''): string
    {
        $hidden = '';
        foreach (['ohnpay_token' => $this->token, 'button' => $button] + $values as $name => $value) {
            $hidden .= '<input type="hidden" name="' . $name . '" value="' . Text::escape($value) . '">';
        }

        return '<form method="post" action="' . Text::escape($this->pageUrl) . '"' . ($fieldsHtml === '' ? ' style="display:inline-block"' : '') . '>'
            . $hidden . $fieldsHtml . '<button type="submit" class="' . $class . '">' . Text::escape($label) . '</button></form> ';
    }

    private function dashboardLink(): string
    {
        return '<a href="' . Text::escape(Api::dashboardUrl()) . '" target="_blank" rel="noopener">' . Text::escape(Text::get('open_dashboard')) . '</a>';
    }

    private static function time(int $time): string
    {
        return date('Y-m-d H:i', $time);
    }
}
