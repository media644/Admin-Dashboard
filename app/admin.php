<?php
/* Shared start for the admin pages: login, security headers, layout and form helpers. */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/booking.php';
require_once __DIR__ . '/twostep.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self' 'inline-speculation-rules'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
header('Cache-Control: no-store');

start_session();

const ADMIN_IDLE_SECONDS = 4 * 3600;
const ADMIN_MAX_SECONDS = 24 * 3600; // then the password is asked again, however busy the day was

/* Starts a login. The session carries a mark of the password it was opened with, so a
   changed password ends every other login at once (see admin()). */
function sign_in(int $id): void
{
    $a = row('SELECT id, password_hash FROM admins WHERE id = ?', [$id]);
    session_regenerate_id(true);
    $_SESSION = ['admin_id' => $id, 'seen' => time(), 'since' => time(), 'pw' => password_mark($a['password_hash']), 'csrf' => bin2hex(random_bytes(32))];
    update('admins', $id, ['last_login' => now_utc()]);
}

function password_mark(string $hash): string { return substr(hash('sha256', 'login ' . $hash), 0, 24); }

function admin(): ?array
{
    static $me = false;
    if ($me !== false) return $me;
    $me = null;
    if (empty($_SESSION['admin_id'])) return null;
    $a = row('SELECT id, email, name, password_hash FROM admins WHERE id = ?', [(int) $_SESSION['admin_id']]);
    if (!$a || time() - (int) ($_SESSION['seen'] ?? 0) > ADMIN_IDLE_SECONDS || time() - (int) ($_SESSION['since'] ?? 0) > ADMIN_MAX_SECONDS
        || !hash_equals(password_mark($a['password_hash']), (string) ($_SESSION['pw'] ?? ''))) {
        $_SESSION = [];
        return null;
    }
    $_SESSION['seen'] = time();
    if (loaded_ahead()) { csrf_token(); session_write_close(); } // so it can't undo what a click saves meanwhile
    unset($a['password_hash']);
    return $me = $a;
}

/* The browser is only getting a page of the menu ready (see the rules in admin_head()):
   nobody has opened it yet, so messages stay for the page that is really opened. */
function loaded_ahead(): bool { return !is_post() && str_contains((string) ($_SERVER['HTTP_SEC_PURPOSE'] ?? ''), 'prefetch'); }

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
function parse_money(?string $s, bool $below = false): ?int
{
    $s = trim(str_replace([',', '$', ' '], '', (string) $s));
    if ($s === '') return null;
    if (!preg_match('/^' . ($below ? '-?' : '') . '\d+(\.\d{1,2})?$/', $s)) throw new InvalidArgumentException('Enter amounts like 350 or 350.50.');
    return (int) round(((float) $s) * 100);
}

/* cents to the value shown in an input */
function money_input(?int $cents): string
{
    if ($cents === null) return '';
    return $cents % 100 ? number_format($cents / 100, 2, '.', '') : (string) intdiv($cents, 100);
}

/* Where an order's payment is; a website has a first payment instead of a deposit. */
function pay_badge(array $b): string
{
    return badge($b['payment_status'], pay_state($b));
}

function badge(string $value, ?string $label = null): string
{
    $labels = [
        'confirmed' => 'Confirmed', 'completed' => 'Completed', 'cancelled' => 'Cancelled',
        'open' => 'Due', 'void' => 'Replaced',
    ] + PAY_LABELS + INQUIRY_STATUSES + RUN_STATUSES + INVOICE_STATUSES;
    return '<span class="badge badge-' . h($value) . '">' . h($label ?? $labels[$value] ?? $value) . '</span>';
}

/* The order status, worked out now (the saved one follows within minutes). */
function stage_badge(array $b): string
{
    $s = order_stage($b);
    return badge('stage-' . $s, (is_web($b) ? ['deposit_paid' => 'First payment paid', 'awaiting_delivery' => 'Awaiting launch'][$s] ?? null : null) ?? ORDER_STAGES[$s]);
}

/* How far an order's agreement is. */
function agreement_badge(array $b, ?array $a = null): string
{
    [$status, $label] = agreement_state($b, $a);
    return badge('agreement-' . $status, $label);
}

/* Small line drawings for the menu. */
function icon(string $name): string
{
    static $paths = [
        'index' => '<path d="M4 11.5 12 5l8 6.5V20h-5.5v-5h-5v5H4z"/>',
        'orders' => '<path d="M6 8h12l1 12H5zM9 8V6.5a3 3 0 0 1 6 0V8"/>',
        'calendar' => '<path d="M5 6h14v14H5zM5 10.5h14M9 3.5V7m6-3.5V7M8.5 14h2m3 0h2m-7 3h2"/>',
        'analytics' => '<path d="M5 20V11m5 9V5m5 15v-7m5 7V8M3 20h18"/>',
        'bookings' => '<path d="M9 7h10M9 12h10M9 17h10M5 7h.01M5 12h.01M5 17h.01"/>',
        'inquiries' => '<path d="M4 6h16v11H11l-4 3.5V17H4z"/>',
        'invoices' => '<path d="M7 4h7l4 4v12H7zM14 4v4h4M10 12.5h5M10 16h5"/>',
        'payments' => '<path d="M4 7h16v11H4zM4 10.5h16M7.5 14.5H11"/>',
        'documents' => '<path d="M4 7V5.5h5.5L11 7h9v12H4z"/>',
        'automations' => '<path d="M13 3.5 5.5 13.5H11l-1 7 8-10.5h-5.5z"/>',
        'notifications' => '<path d="M7 16.5v-6a5 5 0 0 1 10 0v6l1.5 1.5h-13zM10.5 20.5h3"/>',
        'settings' => '<path d="M5 8h8m4 0h2M5 16h2m4 0h8"/><circle cx="15" cy="8" r="2"/><circle cx="9" cy="16" r="2"/>',
        'services' => '<path d="M4 8h3.5L9 6h6l1.5 2H20v11H4z"/><circle cx="12" cy="13" r="3"/>',
        'areas' => '<path d="M12 20.5c4-4.3 6-7.4 6-10a6 6 0 1 0-12 0c0 2.6 2 5.7 6 10z"/><circle cx="12" cy="10.5" r="2"/>',
        'hours' => '<circle cx="12" cy="12" r="8"/><path d="M12 7.5V12l3 2"/>',
        'content' => '<path d="M5 7V5h14v2M12 5v14m-3 0h6"/>',
        'site' => '<path d="M10 6H5v13h13v-5M13 5h6v6m0-6-8 8"/>',
        'logout' => '<path d="M13 5H5v14h8M10 12h10m-3.5-3.5L20 12l-3.5 3.5"/>',
        'menu' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'close' => '<path d="m6 6 12 12M18 6 6 18"/>',
    ];
    return '<svg class="ico" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
}

const ADMIN_MENU = [
    '' => [
        'index' => 'Overview', 'calendar' => 'Calendar', 'orders' => 'Orders', 'bookings' => 'Bookings', 'inquiries' => 'Contacts / Inquiries', 'invoices' => 'Invoices',
        'payments' => 'Payments', 'analytics' => 'Analytics', 'documents' => 'Documents', 'automations' => 'Automations', 'notifications' => 'Notifications', 'settings' => 'Settings',
    ],
    'Website' => ['services' => 'Services and prices', 'areas' => 'Areas and travel', 'hours' => 'Hours', 'content' => 'Website text'],
];

/* Orders where the next step is the owner's: a price to confirm, a payment to discuss or a Net 30 answer. */
const NEEDS_OWNER = "status IN ('pending', 'confirmed') AND (total_cents IS NULL OR terms_status = 'requested' OR payment_status = 'discuss')";

/* The start of a report's time (UTC), for the Analytics page and its downloads. */
function report_from(string $period): string
{
    $d = now_local()->setTime(0, 0);
    $d = match ($period) {
        'month' => $d->modify('first day of this month'),
        'year' => $d->setDate((int) $d->format('Y'), 1, 1),
        '12' => $d->modify('first day of this month')->modify('-11 months'),
        default => $d->setDate(2000, 1, 1),
    };
    return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/* What waits for someone, shown next to the menu's items: [number, what it means]. */
function menu_counts(): array
{
    // one trip to the database for all six: this is on every page
    $n = row('SELECT (SELECT COUNT(*) FROM bookings WHERE ' . NEEDS_OWNER . ") AS orders,
        (SELECT COUNT(*) FROM inquiries WHERE status = 'new') AS inquiries,
        (SELECT COUNT(*) FROM bookings WHERE payment_status = 'overdue' AND status <> 'cancelled') AS invoices,
        (SELECT COUNT(*) FROM bookings WHERE payment_status IN ('failed', 'expired', 'disputed') AND status <> 'cancelled') AS payments,
        (SELECT COUNT(*) FROM automation_runs WHERE status = 'failed' AND updated_at >= ?) AS automations,
        (SELECT COUNT(*) FROM alerts WHERE read_at IS NULL) AS notifications", [gmdate('Y-m-d H:i:s', time() - 14 * 86400)]);
    $means = ['orders' => 'waiting for you', 'inquiries' => 'new', 'invoices' => 'overdue', 'payments' => 'to look at', 'automations' => 'failed', 'notifications' => 'unread'];
    return array_map(fn($key) => [(int) $n[$key], $means[$key]], array_combine(array_keys($means), array_keys($means)));
}

/* A stylesheet or script of the dashboard with a mark made from the file itself. Browsers
   keep these for a year (Caddyfile), and a changed file gets a new mark. */
function asset(string $file): string { return $file . '?v=' . substr((string) md5_file(ROOT . '/admin/' . $file), 0, 8); }

/* Starts a page: the menu on the left, the page's content on the right. On phones the
   menu slides in from the left. */
function admin_head(string $title, string $nav = ''): void
{
    $me = admin();
    if ($me && !loaded_ahead()) {
        sync_overdue();
        after_page(function () { // asks Stripe or PayPal, so it waits until the page was sent
            try { release_stale_holds(); } catch (Throwable $e) { error_log('Stale holds: ' . $e->getMessage()); }
        });
        run_due_jobs_later();
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow"><title>' . h($title) . ' | Admin</title>'
        . '<link rel="icon" href="img/favicon.png"><link rel="preload" href="fonts/archivo-latin.woff2" as="font" type="font/woff2" crossorigin><link rel="preload" href="fonts/michroma-latin.woff2" as="font" type="font/woff2" crossorigin>'
        . '<link rel="stylesheet" href="' . asset('admin.css') . '">' . ($title === 'Settings' ? '<script src="' . asset('sign.js') . '" defer></script><script src="' . asset('qr.js') . '" defer></script>' : '') . '<script src="' . asset('admin.js') . '" defer></script>'
        // a page of the menu starts loading as the pointer or finger reaches its link
        . ($me ? '<script type="speculationrules">{"prefetch":[{"where":{"selector_matches":".side nav a, .log-filter a"},"eagerness":"moderate"}]}</script>' : '') . '</head><body' . ($me ? ' class="app"' : '') . '>';
    if ($me) {
        $counts = menu_counts();
        $waiting = array_sum(array_column($counts, 0));
        $brand = '<img src="img/favicon.png" alt="" width="34" height="34"><span>' . h(setting('business_name', 'Admin')) . '</span>';
        echo '<a class="skip" href="#main">Skip to the page</a>'
            . '<header class="bar"><button class="icon-btn" type="button" aria-expanded="false" aria-controls="side" data-menu>' . icon('menu') . '<span class="visually-hidden">Open the menu' . ($waiting ? ', ' . $waiting . ' things waiting' : '') . '</span>'
            . ($waiting ? '<span class="dot" aria-hidden="true"></span>' : '') . '</button><a class="brand" href="index.php">' . $brand . '</a></header>'
            . '<div class="scrim" data-menu-close></div>'
            . '<aside class="side" id="side"><div class="side-head"><a class="brand" href="index.php">' . $brand . '</a>'
            . '<button class="icon-btn side-close" type="button" data-menu-close>' . icon('close') . '<span class="visually-hidden">Close the menu</span></button></div><nav aria-label="Admin">';
        foreach (ADMIN_MENU as $group => $items) {
            if ($group !== '') echo '<p class="side-label" id="menu-' . strtolower($group) . '">' . h($group) . '</p>';
            echo '<ul' . ($group !== '' ? ' aria-labelledby="menu-' . strtolower($group) . '"' : '') . '>';
            foreach ($items as $key => $label) {
                [$count, $means] = $counts[$key] ?? [0, ''];
                echo '<li><a href="' . $key . '.php"' . ($nav === $key ? ' aria-current="page"' : '') . '>' . icon($key) . '<span>' . h($label) . '</span>'
                    . ($count ? '<span class="count">' . $count . '<span class="visually-hidden"> ' . $means . '</span></span>' : '') . '</a></li>';
            }
            echo '</ul>';
        }
        echo '</nav><ul class="side-end"><li><a href="' . h(site_url('index.html')) . '" target="_blank" rel="noopener">' . icon('site') . '<span>View site</span></a></li>'
            . '<li><form method="post" action="logout.php">' . csrf_field() . '<button type="submit">' . icon('logout') . '<span>Log out</span></button></form></li></ul></aside>';
    }
    echo '<main class="main" id="main" tabindex="-1">';
    if (((stripe_on() && stripe_test_mode()) || (paypal_on() && !paypal_live())) && $me) echo '<p class="banner">Online payments are in test mode: payments here are not real. <a href="golive.php">See what\'s left</a></p>';
    if ($me && $nav !== 'notifications' && !mail_status()['ready']) echo '<p class="banner">Emails aren\'t being sent yet, so you and your customers won\'t get them. <a href="notifications.php?view=email">See what\'s needed</a></p>';
    if (!loaded_ahead()) foreach (take_flashes() as [$kind, $msg]) echo '<p class="flash flash-' . h($kind) . '" role="' . ($kind === 'error' ? 'alert' : 'status') . '">' . h($msg) . '</p>';
}

function admin_foot(): void
{
    echo '</main></body></html>';
}

/* Links that filter a list: ['' => 'All', 'paid' => 'Paid'] kept in ?$key=. */
function filter_tabs(string $page, string $key, string $now, array $options, array $keep = []): string
{
    $out = '<nav class="log-filter" aria-label="Show">';
    foreach ($options as $k => $label) {
        $query = http_build_query(array_filter([$key => $k] + $keep, fn($v) => $v !== ''));
        $out .= '<a href="' . h($page . ($query !== '' ? '?' . $query : '')) . '"' . ((string) $k === $now ? ' aria-current="page"' : '') . '>' . h($label) . '</a>';
    }
    return $out . '</nav>';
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

/* The calendar blocks to choose from, by minutes; $now stays in the list. */
function block_choices(string $none, ?int $now = null): array
{
    $list = [];
    for ($m = 60; $m <= 720; $m += 30) $list[$m] = block_words($m);
    if ($now !== null && $now < WHOLE_DAY) $list[$now] = block_words($now);
    ksort($list);
    return ['' => $none] + $list + [WHOLE_DAY => 'The entire day'];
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

/* ---------- the automations' log ---------- */
/* May the owner try this one again from the log? */
function run_can_retry(array $r): bool
{
    return $r['status'] === 'failed' && ($r['email_id'] || run_handler($r['automation']) !== null);
}

/* Rows of automation_runs as a table. Each row also has mail_status, mail_kind and
   recipient (email_log), and for $all the names of the order, contact and invoice. */
function runs_table(array $list, bool $all, string $back = ''): string
{
    $mail = ['sent' => 'Sent', 'saved' => 'Saved, not sent', 'failed' => 'Failed', 'sending' => 'Sending'];
    $out = '<div class="table-wrap"><table class="log runs"><thead><tr><th>When</th><th>Automation</th>' . ($all ? '<th>For</th>' : '') . '<th>Status</th><th>Email</th></tr></thead><tbody>';
    foreach ($list as $r) {
        $name = AUTOMATIONS[$r['automation']]['name'] ?? $r['automation'];
        $planned = $r['status'] === 'pending';
        $waits = str_starts_with((string) $r['detail'], 'Waiting.');
        $out .= '<tr><td>' . h(local_stamp($planned && !$waits ? $r['due_at'] : ($r['finished_at'] ?: $r['created_at']))) . ($planned && !$waits ? '<br><span class="muted">planned</span>' : '') . '</td>'
            . '<td><strong>' . h($name) . '</strong><br><span class="muted">' . h((string) $r['trigger_text']) . '</span></td>';
        if ($all) {
            $who = $r['booking_name'] ?: ($r['contact_name'] ?: '');
            $out .= '<td>' . ($r['ref'] ? '<a class="ref-link" href="booking.php?id=' . (int) $r['booking_id'] . '">' . h($r['ref']) . '</a><br>' : '')
                . ($r['contact_id'] ? '<a class="text-link" href="inquiries.php?contact=' . (int) $r['contact_id'] . '">' . h($who) . '</a>' : h($who))
                . ($r['number'] ? '<br><span class="muted ref-link">' . h($r['number']) . '</span>' : '') . '</td>';
        }
        $out .= '<td>' . badge('run-' . $r['status'], RUN_STATUSES[$r['status']] ?? $r['status']);
        if ($r['detail'] !== null && $r['automation'] !== 'payment_failed') $out .= '<br><span class="muted">' . h($r['detail']) . '</span>';
        if ($r['error']) $out .= '<br><span class="log-error">' . h($r['error']) . '</span>';
        if ((int) $r['attempts'] > 1) $out .= '<br><span class="muted">' . (int) $r['attempts'] . ' tries</span>';
        if (run_can_retry($r)) {
            $out .= '<form method="post" action="automations.php?view=log">' . csrf_field() . '<input type="hidden" name="action" value="retry"><input type="hidden" name="id" value="' . (int) $r['id'] . '">'
                . '<input type="hidden" name="back" value="' . h($back) . '"><button class="linkish nowrap" type="submit">Try again</button></form>';
        }
        $out .= '</td><td>';
        if ($r['mail_status']) $out .= h($mail[$r['mail_status']] ?? $r['mail_status']) . '<br><span class="muted">' . h($r['mail_kind'] === 'customer' ? (string) $r['recipient'] : 'to you') . '</span>';
        $out .= '</td></tr>';
    }
    return $out . '</tbody></table></div>';
}
