<?php
/* Web development orders. They go through the same six steps as a shoot, with these
   differences:
     - no date is chosen: the first meeting, a phone or video call, is planned with the
       customer after the order, and its day and time added there. There is no travel
     - the customer signs the Web Development Agreement (agreements.php)
     - they pay a first payment to start, or everything; the rest is due before the website
       goes live, once the owner asks for it on the order
     - package prices are starting prices: the owner sets the final price after the meeting
     - monthly maintenance is a wish on the order. Nothing is charged for it at booking.
   A service is one of these when its kind is "web"; each order keeps the kind it had. */
defined('CDI') || exit;

const REST_OPEN = '2099-12-31'; // the due day of the rest, until the owner asks for it: "before launch"
const MEETING_WAYS = ['phone' => 'Phone call', 'video' => 'Video call'];

/* Is this order, or this row of services, for a website? */
function is_web(array $b): bool { return ($b['kind'] ?? '') === 'web'; }

/* What a website's first payment is, in percent of the price. 0: everything at once. */
function web_deposit_percent(): int { return max(0, min(90, (int) setting('web_deposit_percent', '50'))); }

/* A word that differs between a shoot and a website order. */
function kind_word(array $b, string $shoot, string $web): string { return is_web($b) ? $web : $shoot; }

/* "the shoot", or the first meeting of a website. */
function event_word(array $b): string { return is_web($b) ? 'first meeting' : 'shoot'; }

/* Where an order's payment is, in words. A website has a first payment, not a deposit. */
function pay_state(array $b): string { return is_web($b) && $b['payment_status'] === 'deposit_paid' ? 'First payment paid' : pay_label($b['payment_status']); }

/* ---------- what the customer tells us about the website ---------- */
/* From the order form's {web: {meeting, site, like}}, checked. */
function web_from(array $in): array
{
    $w = is_array($in['web'] ?? null) ? $in['web'] : [];
    $text = fn(string $k) => is_string($w[$k] ?? null) ? clean_line($w[$k], 300) : '';
    if (!isset(MEETING_WAYS[$w['meeting'] ?? ''])) throw new InvalidArgumentException('Choose a phone call or a video call for your first meeting.');
    return ['meeting' => $w['meeting'], 'site' => $text('site'), 'like' => $text('like')];
}

function web_details(array $b): array
{
    $w = json_decode((string) ($b['web'] ?? ''), true);
    return (is_array($w) ? $w : []) + ['meeting' => 'phone', 'site' => '', 'like' => ''];
}

/* How the first meeting happens, as [words, link or '']. */
function meeting_way(array $b): array
{
    if (web_details($b)['meeting'] !== 'video') return ['Phone call. We call you at ' . $b['phone'] . '.', ''];
    $link = trim((string) setting('web_meeting_link', ''));
    return $link !== '' ? ['Video call. Join with this link: ' . $link, $link] : ['Video call. We email you the link before the meeting.', ''];
}

/* The same as a sentence in an email, with the link to click. A meeting that has passed
   needs no sentence. */
function meeting_words(array $b): array|string
{
    if (has_day($b) && booking_starts($b) <= now_local()) return '';
    [$say, $link] = meeting_way($b);
    if ($link === '') return web_details($b)['meeting'] === 'video' ? 'It\'s a video call. We email you the link before the meeting.' : 'It\'s a phone call: we call you at ' . $b['phone'] . '.';
    return ['html' => 'It\'s a video call: <a href="' . h($link) . '" style="color:#000;font-weight:600">join the meeting</a>.'];
}

/* ---------- monthly maintenance ---------- */
/* The line on the order for it. It costs nothing until the website is live. */
function monthly_item(array $package): ?array
{
    return $package['monthly_cents'] === null ? null : ['label' => 'Monthly maintenance, from ' . money((int) $package['monthly_cents']) . ' a month', 'cents' => 0, 'kind' => 'monthly'];
}

const MONTHLY_SAYS = 'Starts when your site is live';

/* ---------- the first payment and the rest ---------- */
/* Is only the first payment of this website's price in, with the rest due before launch? */
function rest_open(?array $inv): bool { return $inv !== null && $inv['due_on'] === REST_OPEN && $inv['status'] === 'open'; }

/* What the rest of a price waits for: the launch of a website, or the delivery of media
   from an order without a date. */
function rest_when(array $inv): string { return kind_word(booking_by_id((int) $inv['booking_id']) ?? [], 'before delivery', 'before launch'); }

/* The invoice's due day, for people. */
function due_day(array $inv): string { return $inv['due_on'] === REST_OPEN ? ucfirst(rest_when($inv)) : short_day($inv['due_on']); }

/* What is asked for now: a website's first payment, or everything that is owed. */
function owed_now(array $b, array $inv): int { return is_web($b) && is_deposit($b) ? booking_due_now($b) : invoice_balance($inv); }

/* When a website's new invoice is due: today, or before launch once the work was paid for
   with the first payment (or in full, and the final price came out higher). A final
   payment that was already asked for keeps its day. */
function web_due_day(array $b, string $today): string
{
    $paid = paid_so_far($b);
    if ($paid <= 0 || (is_deposit($b) && $paid < (int) $b['deposit_cents'])) return $today;
    return row("SELECT id FROM events WHERE booking_id = ? AND type = 'final_asked'", [(int) $b['id']]) ? $today : REST_OPEN;
}

/* The website is ready: the owner asks for the rest. The invoice gets a due day and goes
   out with its own words; the usual reminders follow. */
function web_ask_rest(array $b, string $due, string $by): bool
{
    $inv = current_invoice($b);
    if (!is_web($b) || !rest_open($inv)) throw new InvalidArgumentException('There is no final payment to ask for.');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) || $due < now_local()->format('Y-m-d') || $due >= REST_OPEN) throw new InvalidArgumentException('Choose a due date from today on.');
    if ($b['total_cents'] !== null && (int) $b['total_cents'] !== (int) $inv['total_cents']) throw new InvalidArgumentException('The price changed since this invoice. Send a new invoice first.');
    update('invoices', (int) $inv['id'], ['due_on' => $due, 'updated_at' => now_utc()]);
    log_event((int) $b['id'], 'final_asked', $by . ' asked for the final payment of ' . money(invoice_balance($inv), true) . ', due ' . short_day($due) . '.');
    $inv = invoice_by_id((int) $inv['id']);
    return auto_now('invoice_send', 'final:' . (int) $inv['id'] . ':' . $due . ':' . gmdate('YmdHi'), ['booking' => $b, 'invoice' => (int) $inv['id'], 'trigger' => 'You asked for the final payment'],
        fn() => send_invoice_email($b, $inv, 'final'));
}
