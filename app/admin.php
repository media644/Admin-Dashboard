<?php
/* Shared start for the admin pages: login, security headers, layout and form helpers. */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/booking.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
header('Cache-Control: no-store');

start_session();

const ADMIN_IDLE_SECONDS = 4 * 3600;

function admin(): ?array
{
    static $me = false;
    if ($me !== false) return $me;
    $me = null;
    if (empty($_SESSION['admin_id'])) return null;
    if (time() - (int) ($_SESSION['seen'] ?? 0) > ADMIN_IDLE_SECONDS) {
        $_SESSION = [];
        return null;
    }
    $_SESSION['seen'] = time();
    $me = row('SELECT id, email, name FROM admins WHERE id = ?', [(int) $_SESSION['admin_id']]);
    return $me;
}

function require_admin(): array
{
    $me = admin();
    if (!$me) redirect('login.php?next=' . rawurlencode(basename($_SERVER['SCRIPT_NAME']) . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '')));
    if (is_post() && !csrf_ok()) {
        http_response_code(400);
        exit('This form expired. Go back, reload the page and try again.');
    }
    return $me;
}

function redirect(string $to): void
{
    header('Location: ' . $to, true, 303);
    exit;
}

function flash(string $msg, string $kind = 'ok'): void { $_SESSION['flash'][] = [$kind, $msg]; }

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/* "$1,250.50" or "1250.5" to cents; empty to null. */
function parse_money(?string $s): ?int
{
    $s = trim(str_replace([',', '$', ' '], '', (string) $s));
    if ($s === '') return null;
    if (!preg_match('/^\d+(\.\d{1,2})?$/', $s)) throw new InvalidArgumentException('Enter amounts like 350 or 350.50.');
    return (int) round(((float) $s) * 100);
}

/* cents to the value shown in an input */
function money_input(?int $cents): string
{
    if ($cents === null) return '';
    return $cents % 100 ? number_format($cents / 100, 2, '.', '') : (string) intdiv($cents, 100);
}

function badge(string $value): string
{
    $labels = [
        'pending' => 'Pending', 'confirmed' => 'Confirmed', 'completed' => 'Completed', 'cancelled' => 'Cancelled',
        'unpaid' => 'Unpaid', 'overdue' => 'Overdue', 'paid' => 'Paid', 'refunded' => 'Refunded', 'failed' => 'Payment failed',
        'open' => 'Due', 'void' => 'Replaced',
        'new' => 'New', 'replied' => 'Replied', 'archived' => 'Archived',
    ];
    return '<span class="badge badge-' . h($value) . '">' . h($labels[$value] ?? $value) . '</span>';
}

function admin_head(string $title, string $nav = ''): void
{
    $me = admin();
    $items = [
        'index' => 'Dashboard', 'bookings' => 'Bookings', 'invoices' => 'Invoices', 'inquiries' => 'Inquiries', 'services' => 'Services and prices',
        'areas' => 'Areas and travel', 'hours' => 'Hours', 'content' => 'Website text', 'documents' => 'Documents', 'notifications' => 'Notifications', 'settings' => 'Settings',
    ];
    if ($me) { sync_overdue(); release_stale_card_holds(); }
    $newInq = $me ? (int) row("SELECT COUNT(*) AS n FROM inquiries WHERE status = 'new'")['n'] : 0;
    $late = $me ? (int) row("SELECT COUNT(*) AS n FROM bookings WHERE payment_status = 'overdue' AND status <> 'cancelled'")['n'] : 0;
    $failedMail = $me ? (int) row("SELECT COUNT(*) AS n FROM email_log WHERE status = 'failed'")['n'] : 0;
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow"><title>' . h($title) . ' | Admin</title>'
        . '<link rel="icon" href="img/favicon.png"><link rel="stylesheet" href="admin.css"><script src="admin.js" defer></script></head><body>';
    if ($me) {
        echo '<header class="top"><a class="brand" href="index.php"><img src="img/favicon.png" alt="" width="32" height="32"><span>' . h(setting('business_name', 'Admin')) . '</span></a>'
            . '<button class="menu-btn" type="button" aria-expanded="false" aria-controls="nav" data-menu>Menu</button>'
            . '<nav id="nav" class="nav" aria-label="Admin"><ul>';
        foreach ($items as $key => $label) {
            $count = $key === 'inquiries' && $newInq ? ' <span class="count">' . $newInq . '</span>'
                : ($key === 'invoices' && $late ? ' <span class="count" title="Overdue">' . $late . '</span>'
                : ($key === 'notifications' && $failedMail ? ' <span class="count" title="Emails that failed">' . $failedMail . '</span>' : ''));
            echo '<li><a href="' . $key . '.php"' . ($nav === $key ? ' aria-current="page"' : '') . '>' . h($label) . $count . '</a></li>';
        }
        echo '</ul><ul class="nav-end"><li><a href="' . h(site_url('index.html')) . '" target="_blank" rel="noopener">View site</a></li>'
            . '<li><form method="post" action="logout.php">' . csrf_field() . '<button type="submit" class="linkish">Log out</button></form></li></ul></nav></header>';
    }
    echo '<main class="main">';
    if (stripe_on() && stripe_test_mode() && $me) echo '<p class="banner">Stripe is in test mode: payments here are not real.</p>';
    if ($me && $nav !== 'notifications' && !mail_status()['ready']) echo '<p class="banner">Emails aren\'t being sent yet, so you and your customers won\'t get them. <a href="notifications.php">See what\'s needed</a></p>';
    foreach (take_flashes() as [$kind, $msg]) echo '<p class="flash flash-' . h($kind) . '" role="status">' . h($msg) . '</p>';
}

function admin_foot(): void
{
    echo '</main></body></html>';
}

/* <input> helper for the common case */
function input(string $name, $value, string $label, array $attrs = []): string
{
    $id = $attrs['id'] ?? 'f-' . preg_replace('/[^a-z0-9]+/i', '-', $name); // give an id when a name repeats on the page
    unset($attrs['id']);
    $type = $attrs['type'] ?? 'text';
    unset($attrs['type']);
    $hint = $attrs['hint'] ?? '';
    unset($attrs['hint']);
    $extra = '';
    foreach ($attrs as $k => $v) $extra .= ' ' . $k . ($v === true ? '' : '="' . h($v) . '"');
    return '<div class="field"><label for="' . $id . '">' . h($label) . '</label>'
        . ($type === 'textarea'
            ? '<textarea id="' . $id . '" name="' . h($name) . '"' . $extra . '>' . h($value) . '</textarea>'
            : '<input id="' . $id . '" type="' . h($type) . '" name="' . h($name) . '" value="' . h($value) . '"' . $extra . '>')
        . ($hint ? '<p class="hint">' . h($hint) . '</p>' : '') . '</div>';
}

function checkbox(string $name, bool $on, string $label): string
{
    return '<label class="check"><input type="checkbox" name="' . h($name) . '" value="1"' . ($on ? ' checked' : '') . '> ' . h($label) . '</label>';
}

function select(string $name, $value, string $label, array $options): string
{
    $id = 'f-' . preg_replace('/[^a-z0-9]+/i', '-', $name);
    $out = '<div class="field"><label for="' . $id . '">' . h($label) . '</label><select id="' . $id . '" name="' . h($name) . '">';
    foreach ($options as $k => $v) $out .= '<option value="' . h($k) . '"' . ((string) $k === (string) $value ? ' selected' : '') . '>' . h($v) . '</option>';
    return $out . '</select></div>';
}

function short_date(string $day): string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $day, business_tz());
    return $d ? $d->format('D, M j, Y') : $day;
}

/* UTC stamp from the database, shown in business time */
function local_stamp(?string $utc): string
{
    if (!$utc) return '';
    $d = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    return $d->setTimezone(business_tz())->format('M j, Y g:i A');
}
