<?php

/**
 * A shop to click through, on the real OhnPay Sandbox: the plugin's real code in
 * pages that only look like WHMCS, which needs a licence of its own.
 *
 * Run by dev/demo/start.sh, which puts https in front of it: OhnPay sends customers
 * back to https only. It cannot call localhost, so no webhook arrives, and each page
 * here runs the plugin's cron hook first instead.
 */

declare(strict_types=1);

use OhnPay\Whmcs\AdminPage;
use OhnPay\Whmcs\Attempts;
use OhnPay\Whmcs\Endpoint;
use OhnPay\Whmcs\Settings;
use OhnPay\Whmcs\Tests\FakeWhmcs;
use OhnPay\Whmcs\Text;
use WHMCS\Database\Capsule;

ini_set('display_errors', '0');

const SITE = 'https://localhost:8443';
const ADMIN_PAGE = SITE . '/admin/addonmodules.php?module=ohnpay_connect';

// The Sandbox keys of the connected store are kept here, encrypted.
$folder = sys_get_temp_dir() . '/ohnpay-whmcs-sandbox';
is_dir($folder) || mkdir($folder, 0700);
$isNew = !is_file($folder . '/whmcs.sqlite');
if ($isNew) {
    touch($folder . '/whmcs.sqlite');
    file_put_contents($folder . '/key', random_bytes(32));
    chmod($folder . '/key', 0600);
}
putenv('DEMO_DATABASE=' . $folder . '/whmcs.sqlite');

require __DIR__ . '/../../tests/bootstrap.php';
FakeWhmcs::$encryptionKey = (string) file_get_contents($folder . '/key');
session_name('ohnpay_demo');
session_start();

if ($isNew) {
    FakeWhmcs::reset();
    FakeWhmcs::configure('CompanyName', 'Demo Hosting');
    FakeWhmcs::configure('Language', 'thai');
    FakeWhmcs::setGateway(['paymentMode' => 'test']);
    FakeWhmcs::invoice('590.00');
}

// Also when an earlier version of this demo left another one.
FakeWhmcs::configure('SystemURL', SITE . '/');

// Sandbox shows its pay button to admins only.
$_SESSION['adminid'] = $_SESSION['adminid'] ?? 1;
$_SESSION['Language'] = $_SESSION['Language'] ?? 'thai';
Capsule::table('tbladmins')->update(['language' => $_SESSION['Language']]);
Text::useCustomerLanguage($_SESSION['Language']);

$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/demo') {
    demo_button();
} elseif ($path === '/modules/gateways/callback/ohnpay.php') {
    Endpoint::handle($_GET, $_POST, $_SERVER, (string) file_get_contents('php://input'))->send();
} elseif ($path === '/viewinvoice.php') {
    run_cron();
    show('invoice', invoice_page((int) ($_GET['id'] ?? 1)));
} elseif ($path === '/admin/addonmodules.php') {
    Text::useAdminLanguage(1);
    $next = AdminPage::act($_GET, $_POST, $_SESSION, ADMIN_PAGE);
    if ($next !== null) {
        go($next);
    } else {
        run_cron();
        show('admin', AdminPage::html($_SESSION, ADMIN_PAGE));
    }
} elseif ($path === '/admin/invoices.php') {
    go(SITE . '/viewinvoice.php?id=' . (int) ($_GET['id'] ?? 1));
} elseif ($path === '/') {
    go(ADMIN_PAGE);
} else {
    http_response_code(404);
}

function go(string $url): void
{
    header('Location: ' . $url, true, 303);
}

/** What WHMCS's cron does every 5 minutes, without the wait. */
function run_cron(): void
{
    Capsule::table('mod_ohnpay_payments')->whereNotNull('next_check_at')->update(['next_check_at' => time()]);
    FakeWhmcs::runHook('AfterCronJob');
}

/** The demo's own buttons: what WHMCS would have a page for. */
function demo_button(): void
{
    $id = (int) ($_POST['id'] ?? 0);
    $back = (string) ($_POST['back'] ?? '/');

    switch ($_POST['do'] ?? '') {
        case 'invoice':
            $back = '/viewinvoice.php?id=' . FakeWhmcs::invoice((string) random_int(2, 30) . '90.00');
            break;
        case 'cancel':
            FakeWhmcs::update($id, ['status' => 'Cancelled']);
            FakeWhmcs::runHook('InvoiceCancelled', ['invoiceid' => $id]);
            break;
        case 'style':
            $styles = ['redirect' => 'modal', 'modal' => 'inline', 'inline' => 'redirect'];
            FakeWhmcs::setGateway(['checkoutStyle' => $styles[Settings::checkoutStyle()]]);
            break;
        case 'admin':
            $_SESSION['adminid'] = empty($_SESSION['adminid']) ? 1 : 0;
            break;
        case 'language':
            $_SESSION['Language'] = $_SESSION['Language'] === 'thai' ? 'english' : 'thai';
            break;
    }

    go(SITE . '/' . ltrim($back, '/'));
}

/** @param array<string, string> $values */
function button(string $do, string $label, array $values = []): string
{
    $hidden = '';
    foreach (['do' => $do, 'back' => $_SERVER['REQUEST_URI']] + $values as $name => $value) {
        $hidden .= '<input type="hidden" name="' . $name . '" value="' . Text::escape($value) . '">';
    }

    return '<form method="post" action="/demo" style="display:inline-block">' . $hidden . '<button class="btn btn-default btn-sm">' . $label . '</button></form> ';
}

function invoice_page(int $id): string
{
    $invoice = Capsule::table('tblinvoices')->where('id', $id)->first();
    if ($invoice === null) {
        return '<p>ไม่มีใบแจ้งหนี้นี้</p>';
    }

    $rows = '';
    foreach (FakeWhmcs::payments($id) as $payment) {
        $rows .= '<tr><td>OhnPay</td><td>' . Text::escape($payment->transid) . '</td><td class="text-right">' . number_format((float) $payment->amountin, 2) . ' บาท</td></tr>';
    }
    $style = ['Paid' => 'success', 'Unpaid' => 'danger'][$invoice->status] ?? 'default';
    $total = number_format((float) $invoice->total, 2);

    return '<div class="panel panel-default"><div class="panel-body" style="padding:32px">'
        . '<div class="row"><div class="col-xs-6"><h2 style="margin-top:0">Demo Hosting</h2><p class="text-muted">ใบแจ้งหนี้ #' . $id . '</p></div>'
        . '<div class="col-xs-6 text-center"><h2 style="margin-top:0"><span class="label label-' . $style . '">' . strtoupper($invoice->status) . '</span></h2>'
        . ($invoice->status === 'Unpaid' ? ohnpay_link(['invoiceid' => $id]) : '') . '</div></div><hr>'
        . '<table class="table"><thead><tr><th>รายการ</th><th class="text-right">จำนวนเงิน</th></tr></thead><tbody><tr><td>Web Hosting รายเดือน</td><td class="text-right">' . $total . ' บาท</td></tr>'
        . '<tr><th class="text-right">รวม</th><th class="text-right">' . $total . ' บาท</th></tr></tbody></table>'
        . '<h4>การชำระเงิน</h4><table class="table table-condensed"><tbody>' . ($rows ?: '<tr><td class="text-muted">ยังไม่มีรายการ</td></tr>') . '</tbody></table></div></div>';
}

/** The frame around a page: a bar of demo buttons, and a look close to WHMCS's. */
function show(string $kind, string $html): void
{
    $id = $kind === 'invoice' ? (int) ($_GET['id'] ?? 1) : (int) Capsule::table('tblinvoices')->max('id');
    $latest = Attempts::latest($id);
    // Follows a payment made in another tab.
    $isWaiting = $kind === 'invoice' && $latest !== null && $latest->isOpen();

    $bar = '<a class="btn btn-sm btn-' . ($kind === 'admin' ? 'primary' : 'default') . '" href="' . ADMIN_PAGE . '">หลังบ้านแอดมิน</a> '
        . '<a class="btn btn-sm btn-' . ($kind === 'invoice' ? 'primary' : 'default') . '" href="/viewinvoice.php?id=' . $id . '">ใบแจ้งหนี้</a> <span class="sep"></span>'
        . button('invoice', 'ออกใบแจ้งหนี้ใหม่')
        . ($kind === 'invoice' ? button('cancel', 'ยกเลิกใบนี้', ['id' => (string) $id]) : '')
        . button('style', 'หน้าจ่าย: ' . Settings::checkoutStyle())
        . button('admin', 'ดูในฐานะ: ' . (empty($_SESSION['adminid']) ? 'ลูกค้า' : 'แอดมิน'))
        . button('language', $_SESSION['Language'] === 'thai' ? 'ไทย' : 'English');
    $title = $kind === 'admin' ? '<div class="adminbar">WHMCS <small>Addons</small></div><h1 class="addon">OhnPay</h1>' : '';

    echo '<!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>OhnPay for WHMCS</title>'
        . ($isWaiting ? '<meta http-equiv="refresh" content="5">' : '')
        . '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@3.4.1/dist/css/bootstrap.min.css">'
        . '<style>body{background:#f4f5f7}.demo{padding:8px 16px;background:#fff3cd;border-bottom:1px solid #e6d9a2;line-height:2.4}.sep{margin:0 8px}'
        . '.adminbar{padding:12px 20px;background:#1a4d80;color:#fff;font-size:18px}.addon{font-size:26px;margin:20px}main{padding:0 20px 40px}'
        . 'main.invoice{max-width:780px;margin:32px auto}</style>'
        . '</head><body><div class="demo"><strong>WHMCS จำลอง + OhnPay Sandbox จริง</strong> ' . $bar
        . ($isWaiting ? '<br><small>กำลังรอผลการจ่าย หน้านี้ตรวจกับ OhnPay ให้ทุก 5 วินาที</small>' : '')
        . '</div>' . $title . '<main class="' . $kind . '">' . $html . '</main></body></html>';
}
