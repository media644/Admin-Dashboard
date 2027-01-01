<?php
/* The owner's calendar: what is booked on which day, whether it's paid, and the hours each
   booking keeps free. Used by admin/calendar.php, the Overview, and api/calendar.php (the
   private link for a phone's calendar). */
defined('CDI') || exit;

const TRACK_FROM = 6 * 60;  // the bar under a booking runs from 6 AM to midnight
const TRACK_TO = 24 * 60;

/* Bookings with a date from $from to $to, by day, earliest first. Cancelled ones are left
   out, and so are online orders whose payment was never finished. */
function schedule_days(string $from, string $to): array
{
    $out = [];
    $list = rows("SELECT * FROM bookings WHERE day >= ? AND day <= ? AND start_time <> '' AND status IN ('pending', 'confirmed', 'completed')
        AND NOT (status = 'pending' AND payment_method IN ('card', 'ach', 'paypal') AND payment_status IN ('unpaid', 'pending', 'verifying', 'failed') AND hold_until IS NOT NULL AND hold_until < ?)
        ORDER BY day, start_time, id", [$from, $to, now_utc()]);
    foreach ($list as $b) $out[$b['day']][] = $b;
    return $out;
}

/* Is it paid? As [mark, words]: the mark decides how it looks on the calendar. */
function schedule_state(array $b): array
{
    if ($b['status'] === 'pending' && in_array($b['payment_method'], HELD_WAYS, true)) return ['wait', $b['payment_status'] === 'verifying' ? 'Bank check, not booked yet' : 'Paying now'];
    $s = $b['payment_status'];
    if ($s === 'paid') return ['paid', 'Paid'];
    if (in_array($s, ['overdue', 'failed', 'expired', 'disputed'], true)) return ['late', pay_state($b)];
    if (in_array($s, ['deposit_paid', 'processing', 'awaiting_transfer'], true)) return ['part', pay_state($b)];
    if ($b['total_cents'] === null) return ['wait', 'Price to confirm'];
    return ['wait', $s === 'discuss' ? 'Payment to discuss' : 'Not paid yet'];
}

/* When it ends, and until when the calendar is kept free for it, in minutes of the day. */
function schedule_times(array $b): array
{
    $start = minutes($b['start_time']);
    $kept = kept_minutes(['minutes' => (int) $b['duration_minutes'], 'web' => is_web($b), 'block' => $b['block_minutes'] === null ? null : (int) $b['block_minutes']]);
    return ['start' => $start, 'end' => min(WHOLE_DAY, $start + max(30, (int) $b['duration_minutes'])), 'whole' => $kept >= WHOLE_DAY, 'kept' => min(WHOLE_DAY, $start + $kept)];
}

function minute_time(int $m): string { return $m >= WHOLE_DAY ? 'midnight' : nice_time(hm($m)); }

/* The bar under a booking: grey for the time kept free, black for the shoot itself. */
function schedule_track(array $b): string
{
    $t = schedule_times($b);
    $x = fn(int $m) => round(100 * (max(TRACK_FROM, min(TRACK_TO, $m)) - TRACK_FROM) / (TRACK_TO - TRACK_FROM), 2);
    [$from, $to] = $t['whole'] ? [TRACK_FROM, TRACK_TO] : [$t['start'], $t['kept']];
    return '<svg class="track" width="100%" height="12" aria-hidden="true"><rect class="track-day" width="100%" height="12" rx="6"/>'
        . '<rect class="track-kept" x="' . $x($from) . '%" width="' . max(1, $x($to) - $x($from)) . '%" height="12" rx="6"/>'
        . '<rect class="track-shoot" x="' . $x($t['start']) . '%" width="' . max(1.5, $x($t['end']) - $x($t['start'])) . '%" height="12" rx="6"/></svg>';
}

function schedule_axis(): string { return '<p class="track-axis" aria-hidden="true"><span>6 AM</span><span>Noon</span><span>6 PM</span><span>Midnight</span></p>'; }

/* The schedule of one day. */
function schedule_list(array $bookings): string
{
    $out = schedule_axis() . '<ol class="schedule">';
    foreach ($bookings as $b) {
        $t = schedule_times($b);
        [$mark, $words] = schedule_state($b);
        $address = booking_address($b);
        $out .= '<li class="is-' . $mark . '"><div class="schedule-head"><strong>' . h(nice_time($b['start_time'])) . ' to ' . h(minute_time($t['end'])) . '</strong><span class="agenda-state">'
            . ($b['status'] === 'completed' ? badge('completed') . ' ' : ($b['status'] === 'pending' ? badge('pending', 'Not confirmed') . ' ' : '')) . '<span class="badge mark-' . $mark . '">' . h($words) . '</span></span></div>'
            . schedule_track($b)
            . '<p class="schedule-what"><a href="booking.php?id=' . (int) $b['id'] . '">' . h($b['service_name']) . ($b['package_name'] ? ', ' . h($b['package_name']) : '') . (is_web($b) ? ', first meeting' : '') . '</a>'
            . ($b['total_cents'] !== null ? '<span class="muted">' . h(money((int) $b['total_cents'])) . '</span>' : '') . '</p>'
            . '<p><strong>' . h($b['name']) . '</strong>' . ($b['company'] ? ', ' . h($b['company']) : '') . '. <a class="text-link" href="tel:' . h(preg_replace('/[^0-9+]/', '', $b['phone'])) . '">' . h($b['phone']) . '</a></p>'
            . (is_web($b) ? '<p class="muted">' . h(meeting_way($b)[0]) . '</p>' : '<p><a class="text-link" href="https://www.google.com/maps/search/?api=1&amp;query=' . rawurlencode($address) . '" target="_blank" rel="noopener">' . h($address) . '</a></p>')
            . '<p class="muted">' . ($t['whole'] ? 'Nothing else can be booked on this day.' : 'The calendar is kept free until ' . h(minute_time($t['kept'])) . '.') . '</p></li>';
    }
    return $out . '</ol>';
}

/* ---------- the private link for a phone's calendar ---------- */
function calendar_feed_url(): string
{
    $k = (string) setting_now('calendar_feed');
    return $k === '' ? '' : app_url('api/calendar.php?k=' . $k);
}

/* The bookings as a calendar file (iCalendar): a month back, a year ahead. */
function calendar_file(): string
{
    $esc = fn(string $s) => str_replace(["\\", ';', ',', "\r\n", "\n"], ["\\\\", '\;', '\,', '\n', '\n'], $s);
    $utc = fn(DateTimeImmutable $d) => $d->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Complete Drone Imagery//Bookings//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
        'X-WR-CALNAME:' . $esc(setting('business_name', 'Bookings')), 'REFRESH-INTERVAL;VALUE=DURATION:PT1H', 'X-PUBLISHED-TTL:PT1H'];
    $now = now_local();
    $host = parse_url(app_url(), PHP_URL_HOST) ?: 'localhost';
    foreach (schedule_days($now->modify('-31 days')->format('Y-m-d'), $now->modify('+366 days')->format('Y-m-d')) as $list) {
        foreach ($list as $b) {
            $t = schedule_times($b);
            $start = booking_starts($b);
            $lines = array_merge($lines, ['BEGIN:VEVENT', 'UID:' . strtolower($b['ref']) . '@' . $host, 'DTSTAMP:' . $utc(new DateTimeImmutable($b['updated_at'] ?: $b['created_at'], new DateTimeZone('UTC'))),
                'DTSTART:' . $utc($start), 'DTEND:' . $utc($start->modify('+' . max(30, $t['end'] - $t['start']) . ' minutes')),
                'SUMMARY:' . $esc($b['service_name'] . (is_web($b) ? ', first meeting' : '') . ', ' . $b['name'] . ($b['status'] === 'pending' ? ' (not confirmed)' : '')),
                'LOCATION:' . $esc(is_web($b) ? meeting_way($b)[0] : booking_address($b)),
                'DESCRIPTION:' . $esc(($b['package_name'] ? $b['package_name'] . "\n" : '') . $b['phone'] . "\n" . schedule_state($b)[1] . "\n" . $b['ref'] . "\n" . app_url('admin/booking.php?id=' . (int) $b['id'])),
                'STATUS:' . ($b['status'] === 'pending' ? 'TENTATIVE' : 'CONFIRMED'), 'END:VEVENT']);
        }
    }
    $lines[] = 'END:VCALENDAR';
    $out = '';
    foreach ($lines as $l) { // lines of at most 75 bytes, never cut inside a letter
        while (strlen($l) > 73) {
            $part = mb_strcut($l, 0, 73, 'UTF-8');
            $out .= $part . "\r\n";
            $l = ' ' . substr($l, strlen($part));
        }
        $out .= $l . "\r\n";
    }
    return $out;
}
