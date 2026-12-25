# OhnPay for WHMCS

Take bank transfers and other Thai payments in WHMCS. The money goes straight to the store's own account; [OhnPay](https://ohnpay.com) verifies the payment and the plugin records it on the invoice.

> **Not ready for shops.** It has only run against a stand-in for WHMCS. Try it on a licensed WHMCS first: see [Before a release](#before-a-release).

Needs PHP 7.4 or later and clients billed in Thai baht.

## Install

1. Download `ohnpay-whmcs.zip` from [Releases](https://github.com/ohnpay/ohnpay-whmcs/releases) and unpack it in the WHMCS folder. Do not use **Code > Download ZIP** or "Source code (zip)": they lack the OhnPay SDK and do not work. The zip adds `modules/gateways/ohnpay*` and `modules/addons/ohnpay_connect`.
2. Activate the addon **OhnPay** in System Settings > Addon Modules, and give your admin role access.
3. Activate the gateway **OhnPay** in System Settings > Payment Gateways. It starts in Sandbox.
4. Open Addons > OhnPay, press **Connect to OhnPay** under Sandbox or Live, pick the store and allow the site.
5. Try a payment in Sandbox, then set the gateway's mode to Live.

In Sandbox only a signed-in admin sees the pay button. A test payment marks a real invoice as paid and can turn its services on.

The admin area must be open at the same address as the System URL to connect. Its URL, with a renamed admin folder, goes to the OhnPay dashboard as the way back; customers never see it.

## Checkout

The gateway's **Checkout** setting picks what the customer sees after pressing the pay button:

| Setting | What happens |
|---|---|
| Redirect (default) | They go to the OhnPay page and come back |
| Modal | The payment page opens over the invoice |
| Inline | It opens inside the invoice |

Modal and Inline load `https://js.ohnpay.com/v1/ohnpay.js`. They need a connected site, or with keys typed by hand this site in the store's Allowed origins. Where they cannot open, the customer goes to the OhnPay page instead. Every style makes the OhnPay Order only when the button is pressed, and reads the result from OhnPay's API.

## How an invoice follows its payment

The status is always read from OhnPay's API with the shop's key. A webhook, the customer's return and the WHMCS cron only say that it is time to read it.

| OhnPay | WHMCS |
|---|---|
| `PENDING`, `VERIFYING` | Unpaid |
| `REVIEW` (another amount was transferred) | Unpaid, listed in Addons > OhnPay until the shop decides in the OhnPay dashboard |
| `PAID` | The payment is recorded once, and WHMCS does the rest |
| `EXPIRED`, `CANCELLED` | Unpaid; the customer can pay again |

Some money waits for a person. It is listed in Addons > OhnPay, written to the Activity Log and emailed to the admins:

| What happened | Recorded |
|---|---|
| The amount due changed after the customer opened the page | Yes, as received |
| The invoice was paid already, cancelled, refunded or deleted | No |
| OhnPay's payment does not match the invoice | No |
| The store refunded the customer through OhnPay | No; record the refund in WHMCS too |

While received money is not recorded, the customer cannot pay that invoice again. Press **Done** in Addons > OhnPay once you have refunded or credited it: if the invoice is open again, it can then be paid.

Cancelling an invoice, paying it another way or changing its payment method closes the OhnPay page.

## Connection

Disconnecting deletes the key once OhnPay confirms it, or refuses the key. When OhnPay does not answer, the key stays so it can be tried again. Keys typed by hand are only deleted here: revoke them in the dashboard.

Keys are encrypted by WHMCS and kept with the site's address. A copy at another address does not use them. Deactivating the addon keeps the keys and payments, and takes the pay button away.

## Code

```text
modules/
├── gateways/
│   ├── ohnpay.php               # the gateway: settings and pay button
│   ├── callback/ohnpay.php      # every public request
│   └── ohnpay/
│       ├── lang/                # English and Thai
│       └── src/
│           ├── Endpoint.php     # pay, return and webhook
│           ├── Checkout.php     # starts a payment, or finds the one still open
│           ├── PaymentSync.php  # every status change
│           ├── Ledger.php       # records money in WHMCS
│           ├── Attention.php    # tells the shop to look
│           └── ...
└── addons/ohnpay_connect/
    ├── ohnpay_connect.php       # connection, status and what needs a person
    └── hooks.php                # invoice hooks and the cron
```

For development, define `OHNPAY_BASE_URL` (with `/v1`) and `OHNPAY_DASHBOARD_URL` in `configuration.php` to use another API server and dashboard.

## Development

```bash
composer install
composer test          # on SQLite
node --test tests/checkout.test.mjs   # the browser script
dev/test-mysql.sh      # the same on MySQL, with its real locks; needs Docker
composer analyse
dev/build.sh           # dist/ohnpay-whmcs.zip; needs Docker
```

The tests need PHP 8.2 or later, because Composer refuses the older test packages for security advisories. On PHP 7.4 the build only checks that every class of the zip loads.

The build moves the SDK to the namespace `OhnPay\Whmcs\Sdk`, so another module may bring its own version, and stops if a file seems to contain an API key.

### Try it on the real Sandbox

```bash
dev/demo/start.sh   # https://localhost:8443; needs Node
```

The browser warns about the certificate once, as it is made on your machine. The demo has pages that only look like WHMCS, around the plugin's real code. Connect them to your store's Sandbox and pay with a test slip. OhnPay cannot call `localhost`, so the pages run the plugin's cron hook on each view instead of waiting for a webhook.

### Before a release

On WHMCS 8.13 and 9.0, with the zip and Sandbox:

- Connect, pay, disconnect, also with a renamed admin folder.
- Let the webhook, the return and the cron arrive together: one payment, and the service is turned on once.
- See what WHMCS does with more or less than the amount due. Its documentation does not say.
- Check that the admin email arrives.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE). The zip includes the [OhnPay PHP SDK](https://github.com/ohnpay/ohnpay-php), under the MIT license.
