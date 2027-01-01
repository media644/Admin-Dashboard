<?php
/* Alerts to the business: one for each important thing that happens on the website or in
   the dashboard. Each is kept on the dashboard's Notifications page and emailed. Every
   alert goes through notify_admin(), which
     - saves it for the dashboard first, even when its email is off or can't be sent
     - skips alert types switched off in Notification settings (admin/notifications.php)
     - sends to the addresses saved there (setting notify_email, comma separated)
     - never sends the same event twice (each alert has a key, kept in email_log)
     - never stops the action that caused it: errors are logged, not thrown.
   Call it only after the action has been saved. */
defined('CDI') || exit;

/* Alert types: key => [name in settings, what it covers, short label on the email]. */
const NOTIFY_TYPES = [
    'website' => [
        'booking_new' => ['New order or booking', 'A customer places an order on the website, however they pay, or with a price to confirm or a Net 30 request.', 'New order'],
        'booking_reminder' => ['Booking reminders', 'A shoot or a first meeting starts in 24 hours, and again 1 hour before.', 'Reminder'],
        'payment_online' => ['Online payment received', 'A payment made on the website goes through, in full, a deposit or part.', 'Payment received'],
        'payment_problem' => ['Payment failed, late, refunded or disputed', 'A payment fails, a transfer doesn\'t arrive, money is refunded or disputed, or money arrives for a cancelled booking.', 'Payment problem'],
        'booking_cancelled' => ['Booking cancelled on the website', 'A booking is cancelled because its payment was never finished or the time was taken.', 'Booking cancelled'],
        'invoice_overdue' => ['Invoice overdue', 'An unpaid invoice passes its due date.', 'Invoice overdue'],
        'agreement' => ['Agreement signed', 'An agreement is signed by the customer and by you, with the signed copy, or a customer signed one from their link.', 'Agreement'],
        'contact' => ['Contact form message', 'Someone sends a message through the contact form.', 'Contact form'],
    ],
    'dashboard' => [
        'admin_status' => ['Booking approved, rejected or completed', 'A booking\'s status changes in the dashboard: confirmed, cancelled, completed or back to pending.', 'Booking status'],
        'admin_reschedule' => ['Booking rescheduled', 'A booking\'s date, time or length changes.', 'Rescheduled'],
        'admin_invoice' => ['Invoice created, sent or updated', 'An invoice is made, emailed again or reminded, its due date moves, or the booking\'s price changes.', 'Invoice'],
        'admin_payment' => ['Payment recorded or changed', 'A payment is marked received, or a payment status is changed by hand (including failed or refunded).', 'Payment'],
        'admin_catalog' => ['Services, prices, hours, website text or documents changed', 'A service, package, add on, travel area, opening hours or a blocked day is added, changed or removed.', 'Services and hours'],
        'admin_account' => ['Logins and settings changed', 'An admin login is added or removed, a password changes, or business, payment or notification settings are saved.', 'Admin update'],
    ],
];

function notify_types(): array
{
    return NOTIFY_TYPES['website'] + NOTIFY_TYPES['dashboard'];
}

function notify_enabled(string $type): bool
{
    return (string) setting('notify_on_' . $type, '1') !== '0';
}

/* Who gets alerts: the addresses in Notification settings, or the business email. */
function notify_recipients(): array
{
    $list = mail_recipients((string) setting('notify_email', ''));
    if (!$list) $list = mail_recipients((string) setting('email', ''));
    return array_slice($list, 0, 5);
}

/* "Thu, Dec 17, 2026 at 3:12 PM Eastern Time" */
function notify_stamp(?DateTimeImmutable $at = null): string
{
    return ($at ?? now_local())->format('D, M j, Y \a\t g:i A') . ' Eastern Time';
}

/* Sends one alert. $key names the event (the same key is never emailed twice). Returns
   true when it was sent, or was sent before. */
function notify_admin(string $type, string $key, string $subject, string $title, array $paras, array $rows = [], ?array $button = null, ?int $booking_id = null, ?string $reply_to = null, array $refs = [], array $files = []): bool
{
    try {
        $types = notify_types();
        if (!isset($types[$type])) return false;
        // what the website does by itself is also in the automations' log
        $log = function (string $status, string $detail = '', string $error = '', int $email = 0) use ($type, $key, $booking_id, $refs): void {
            if (!isset(AUTOMATIONS['alert_' . $type])) return;
            run_note('alert_' . $type, $key, $refs + ($booking_id ? ['booking' => booking_by_id($booking_id)] : []), $status, $detail, $error, $email);
        };
        $button = $button ?? ['Open the dashboard', app_url('admin/')];
        alert_save($type, $key, $title, $paras, $button[1], $booking_id);
        if (!notify_enabled($type)) { $log('skipped', 'Switched off. It\'s still on the Notifications page.'); return false; }
        $to = notify_recipients();
        if (!$to) { $log('failed', '', 'No address for alerts is set on the Notifications page.'); return false; }
        $stamp = notify_stamp();
        // a reminder already names the shoot's own date and time; a second one would confuse
        if ($type !== 'booking_reminder') $rows = ['Date and time' => $stamp] + $rows;
        $o = [
            'label' => $types[$type][2],
            'stamp' => '',
            'preheader' => html_entity_decode(strip_tags((string) ($paras[0] ?? '')), ENT_QUOTES, 'UTF-8'),
            'note' => 'You get this alert because this address is set to receive website notifications. Choose which alerts you get in '
                . '<a href="' . h(app_url('admin/notifications.php')) . '" style="color:#000">Notification settings</a>.',
        ];
        mail_last_id(0);
        $ok = send_mail(implode(', ', $to), $subject, email_text($title, $paras, $rows, $button, [], $o), email_html($title, $paras, $rows, $button, [], $o),
            $reply_to, mail_files($files), ['kind' => 'alert', 'type' => $type, 'key' => 'alert:' . $key, 'booking_id' => $booking_id, 'files_ref' => $files ?: null]);
        $mail = mail_last_id();
        $log($ok ? 'successful' : 'failed', '', $ok ? '' : (string) (row('SELECT error FROM email_log WHERE id = ?', [$mail])['error'] ?? 'The email wasn\'t sent.'), $mail);
        return $ok;
    } catch (Throwable $e) {
        error_log('Alert ' . $type . ' failed: ' . $e->getMessage());
        return false;
    }
}

/* Keeps an alert for the dashboard, once per event. */
function alert_save(string $type, string $key, string $title, array $paras, string $link, ?int $booking_id): void
{
    try {
        $key = mb_substr($key, 0, 190);
        if (row('SELECT id FROM alerts WHERE dedupe_key = ?', [$key])) return;
        $admin = app_url('admin/');
        insert('alerts', [
            'type' => $type,
            'dedupe_key' => $key,
            'title' => mb_substr($title, 0, 300),
            'body' => html_entity_decode(strip_tags(implode("\n", array_map('strval', $paras))), ENT_QUOTES, 'UTF-8'),
            'link' => str_starts_with($link, $admin) ? mb_substr(substr($link, strlen($admin)), 0, 300) : null,
            'booking_id' => $booking_id,
            'created_at' => now_utc(),
            // what someone did in the dashboard is history, not news
            'read_at' => isset(NOTIFY_TYPES['dashboard'][$type]) ? now_utc() : null,
        ]);
    } catch (Throwable $e) {
        error_log('Dashboard alert not saved: ' . $e->getMessage());
    }
}

function alerts_unread(): int { return (int) row('SELECT COUNT(*) AS n FROM alerts WHERE read_at IS NULL')['n']; }

/* An alert about one booking, with its details and a link to it in the dashboard. $files
   are attached, like in mail_files(). */
function notify_booking_alert(string $type, string $key, array $b, string $subject, string $title, array $paras, array $extra_rows = [], array $files = []): bool
{
    try {
        $b = booking_by_id((int) $b['id']) ?? $b;
        $rows = $extra_rows + booking_rows($b, true);
        $button = ['Open booking ' . $b['ref'], app_url('admin/booking.php?id=' . (int) $b['id'])];
        return notify_admin($type, $key, $subject, $title, $paras, $rows, $button, (int) $b['id'], $b['email'], [], $files);
    } catch (Throwable $e) {
        error_log('Alert ' . $type . ' failed: ' . $e->getMessage());
        return false;
    }
}

/* An alert about a change in the dashboard that isn't about one booking. $what is a
   list of what changed. */
function notify_admin_change(string $type, string $subject, string $title, string $who, array $what, string $page): bool
{
    $rows = ['Changed by' => $who !== '' ? $who : 'An admin'];
    if ($what) $rows['What changed'] = implode("\n", $what);
    return notify_admin($type, 'change:' . bin2hex(random_bytes(8)), $subject, $title, [h($who !== '' ? $who : 'An admin') . ' made this change in the dashboard.'], $rows, ['Open in the dashboard', app_url('admin/' . $page)]);
}

/* A payment just saved: tells the business. Stripe payments are "Online payment
   received"; ones recorded in the dashboard are "Payment recorded". */
function notify_payment(array $b, ?array $inv, array $p, string $by): void
{
    $online = $by === '' || $by === 'the website';
    $amount = money((int) $p['amount_cents'], true);
    $full = !$inv || $inv['status'] === 'paid';
    $rows = ['Amount' => $amount, 'Method' => $p['method']];
    if ($p['reference']) $rows['Reference'] = $p['reference'];
    if ($inv) {
        $rows['Invoice'] = $inv['number'] . ', ' . ($full ? 'paid in full' : money(invoice_balance($inv), true) . ' still owed');
    }
    if (!$online) $rows['Recorded by'] = $by;
    $subject = ($full ? 'Payment received: ' : 'Part payment received: ') . $amount . ' for ' . $b['ref'] . ', ' . $b['name'];
    $title = $online ? ($full ? 'A customer paid online' : 'A customer made a part payment online') : ($full ? 'Payment recorded, booking paid in full' : 'Part payment recorded');
    notify_booking_alert($online ? 'payment_online' : 'admin_payment', 'payment:' . (int) $p['id'], $b, $subject, $title,
        [h($b['name']) . ' paid ' . h($amount) . ' for booking ' . h($b['ref']) . ($full ? ', which is now paid in full.' : '.')], $rows);
}

/* What a booking's status change means, in plain words. */
function status_change_words(string $from, string $to): string
{
    if ($to === 'confirmed') return $from === 'pending' ? 'approved' : 'confirmed';
    if ($to === 'cancelled') return $from === 'pending' ? 'rejected' : 'cancelled';
    if ($to === 'completed') return 'completed';
    return 'set back to pending';
}

/* "Price: $350 to $375" lines for what differs between $old and $new, for the fields in
   $labels (field => name). */
function change_lines(array $old, array $new, array $labels): array
{
    $out = [];
    foreach ($labels as $k => $label) {
        if (!array_key_exists($k, $new)) continue;
        $a = $old[$k] ?? null;
        $b = $new[$k];
        if ((string) $a === (string) $b) continue;
        $out[] = $label . ': ' . change_value($k, $a) . ' to ' . change_value($k, $b);
    }
    return $out;
}

function change_value(string $k, $v): string
{
    if ($v === null || $v === '') return 'empty';
    if (str_ends_with($k, '_cents')) return money((int) $v);
    if ($k === 'tiers') return implode(', ', array_map(fn($x) => $x === '' ? 'to confirm' : money((int) $x), explode(',', (string) $v)));
    if ((in_array($k, ['active', 'timed', 'starting_at', 'stripe_tax'], true) || str_starts_with($k, 'allow_'))) return (string) $v === '1' ? 'on' : 'off';
    if ($k === 'book_rules') return implode('; ', rules_words((string) $v));
    if ($k === 'included_addons') return implode(', ', array_column(rows('SELECT name FROM addons WHERE id IN (' . (implode(',', included_addons(['included_addons' => $v])) ?: '0') . ') ORDER BY sort, id'), 'name')) ?: 'none';
    $s = preg_replace('/\s*\n\s*/', ', ', trim((string) $v));
    return mb_strlen($s) > 90 ? mb_substr($s, 0, 87) . '...' : $s;
}

function admin_who(array $me): string
{
    return (string) ($me['name'] ?: $me['email']);
}
