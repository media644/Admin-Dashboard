<?php
/* Bookings: the catalog, prices, open times, creating a booking, payments and emails.
   Every price is worked out here on the server from the database; what the browser
   sends is only the customer's choices. */
defined('CDI') || exit;
require_once __DIR__ . '/web.php';
require_once __DIR__ . '/content.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/templates.php';
require_once __DIR__ . '/automations.php';
require_once __DIR__ . '/agreements.php';
require_once __DIR__ . '/stripe.php';
require_once __DIR__ . '/invoices.php';
require_once __DIR__ . '/notify.php';
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/checkout.php';
require_once __DIR__ . '/webhooks.php';
require_once __DIR__ . '/reminders.php';

const ACTIVE_STATUSES = ['pending', 'confirmed'];
const PAYLATER_OPEN = 3;      // unpaid Book now, pay later orders one customer can have at a time
const PAYLATER_OPEN_KNOWN = 10; // once they have paid for an order
const US_STATES = ['AL', 'AK', 'AZ', 'AR', 'CA', 'CO', 'CT', 'DE', 'DC', 'FL', 'GA', 'HI', 'ID', 'IL', 'IN', 'IA', 'KS', 'KY', 'LA', 'ME', 'MD', 'MA', 'MI', 'MN', 'MS', 'MO', 'MT', 'NE',
    'NV', 'NH', 'NJ', 'NM', 'NY', 'NC', 'ND', 'OH', 'OK', 'OR', 'PA', 'RI', 'SC', 'SD', 'TN', 'TX', 'UT', 'VT', 'VA', 'WA', 'WV', 'WI', 'WY',
    'OTHER']; // what the website from before December 31, 2026 sends for every state but FL and GA

/* ---------- formatting ---------- */
function nice_date(string $day): string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $day, business_tz());
    return $d ? $d->format('l, F j, Y') : $day;
}

function nice_time(string $hm): string
{
    $d = DateTimeImmutable::createFromFormat('!H:i', $hm, business_tz());
    return $d ? $d->format('g:i A') : $hm;
}

/* Does a service ask for a date and time when it's ordered? Web development and construction
   progress don't (the client's change, December 30, 2026): neither is done in one day, so
   the dates are planned with the customer after the order. Set on each service. */
function is_timed(array $service): bool { return (int) ($service['timed'] ?? 1) === 1; }

/* Does this order come with a date and time? Services without one get it later, on the
   order. The website from before December 31, 2026 still asks for one with construction
   progress: a date that was chosen there is kept. */
function order_timed(array $service, array $in): bool
{
    return is_timed($service) || (!is_web($service) && is_string($in['date'] ?? null) && $in['date'] !== '' && is_string($in['time'] ?? null) && $in['time'] !== '');
}

/* The same for the service of an order. */
function asks_day(array $b): bool
{
    static $timed = [];
    $id = (int) ($b['service_id'] ?? 0);
    return $timed[$id] ??= is_timed(row('SELECT timed FROM services WHERE id = ?', [$id]) ?? []);
}

/* Does this order have its day and time? One without them gets them on the order. */
function has_day(array $b): bool { return (string) ($b['day'] ?? '') !== '' && (string) ($b['start_time'] ?? '') !== ''; }

/* What an order without a date says in its place. */
function plan_words(array $b): string { return kind_word($b, 'We\'ll plan the dates with you.', 'We\'ll plan your first meeting with you.'); }

/* An order as the customer calls it: the shoot or the meeting, once it has a date. */
function order_word(array $b): string { return has_day($b) ? event_word($b) : kind_word($b, 'booking', 'website project'); }

function minutes(string $hm): int
{
    [$h, $m] = array_map('intval', explode(':', $hm) + [0, 0]);
    return $h * 60 + $m;
}

function hm(int $minutes): string
{
    return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
}

function lines_of(?string $s): array
{
    return array_values(array_filter(array_map('trim', explode("\n", (string) $s)), fn($l) => $l !== ''));
}

function tiers_of(?string $s): ?array
{
    if ($s === null || trim($s) === '') return null;
    return array_map(fn($v) => trim($v) === '' ? null : (int) $v, explode(',', $s));
}

/* ---------- catalog ---------- */
/* $web: with web development, for pages that know how to order it. */
function catalog(bool $web = true): array
{
    $services = array_values(array_filter(rows('SELECT * FROM services WHERE active = 1 ORDER BY sort, id'), fn($s) => $web || !is_web($s)));
    $cats = rows('SELECT * FROM categories WHERE active = 1 ORDER BY sort, id');
    $packs = rows('SELECT * FROM packages WHERE active = 1 ORDER BY sort, id');
    $adds = rows('SELECT * FROM addons WHERE active = 1 ORDER BY sort, id');

    $byCat = [];
    foreach ($packs as $p) {
        $byCat[$p['category_id']]['packages'][] = [
            'id' => (int) $p['id'],
            'title' => $p['title'],
            'name' => $p['full_name'],
            'price' => $p['price_cents'] === null ? null : (int) $p['price_cents'],
            'tiers' => tiers_of($p['tiers']),
            'bullets' => lines_of($p['bullets']),
        ] + (($in = included_addons($p)) ? ['included' => $in] : []) + ((int) $p['starting_at'] === 1 ? ['starting' => true] : []) + ($p['monthly_cents'] !== null ? ['monthly' => (int) $p['monthly_cents']] : []);
    }
    foreach ($adds as $a) {
        $byCat[$a['category_id']]['addons'][] = [
            'id' => (int) $a['id'],
            'name' => $a['name'],
            'note' => $a['note'],
            'price' => $a['price_cents'] === null ? null : (int) $a['price_cents'],
            'tiers' => tiers_of($a['tiers']),
        ];
    }
    $serviceSlug = [];
    foreach ($services as $s) $serviceSlug[$s['id']] = $s['slug'];

    $categories = [];
    foreach ($cats as $c) {
        if (!isset($serviceSlug[$c['service_id']])) continue;
        $categories[] = [
            'id' => (int) $c['id'],
            'slug' => $c['slug'],
            'service' => $serviceSlug[$c['service_id']],
            'title' => $c['title'],
            'intro' => lines_of($c['intro']),
            'note' => $c['note_title'] ? ['title' => $c['note_title'], 'text' => (string) $c['note_text']] : null,
            'sizes' => lines_of($c['sizes']),
            'cols' => (int) $c['cols'],
            'packages' => $byCat[$c['id']]['packages'] ?? [],
            'addons' => $byCat[$c['id']]['addons'] ?? [],
        ];
    }

    $areas = [];
    foreach (rows('SELECT * FROM areas WHERE active = 1 ORDER BY sort, id') as $a) {
        $areas[] = [
            'id' => (int) $a['id'],
            'name' => $a['name'],
            'fee' => $a['fee_cents'] === null ? null : (int) $a['fee_cents'],
            'zips' => array_values(array_filter(preg_split('/[^0-9]+/', (string) $a['zips']))),
        ];
    }

    return [
        'services' => array_map(fn($s) => [
            'slug' => $s['slug'], 'name' => $s['name'], 'description' => $s['description'], 'image' => $s['image'],
        ] + (is_web($s) ? ['kind' => 'web'] : []) + (is_timed($s) ? [] : ['timed' => false]), $services),
        'categories' => $categories,
        'areas' => $areas,
        'payments' => pay_options(),
        'agreement' => agreement_link(),
        // documents to read before ordering, each for some services or for all
        'requirements' => array_map(fn($d) => ['title' => $d['title'], 'url' => str_starts_with($d['url'], 'api/') ? app_url($d['url']) : $d['url'], 'services' => $d['services']], documents_public('requirements')),
        'lead_hours' => max(0, (int) setting('lead_hours', '48')),
        'hours' => hours_list(),
        'area_text' => setting('area_text'),
    ];
}

/* The add ons that are already part of a package (their ids, ticked on the package's page):
   they aren't offered with it, and never charged on top of it. */
function included_addons(array $package): array
{
    return array_values(array_filter(array_map('intval', explode(',', (string) ($package['included_addons'] ?? '')))));
}

function service_row(string $slug): ?array
{
    return row('SELECT * FROM services WHERE slug = ? AND active = 1', [$slug]);
}

/* ---------- hours and open times ---------- */
function hours(): array
{
    $h = json_decode((string) setting('hours', '[]'), true);
    $out = [];
    for ($i = 0; $i < 7; $i++) {
        $d = $h[$i] ?? ($h[(string) $i] ?? null);
        $out[$i] = (is_array($d) && count($d) === 2 && minutes($d[1]) > minutes($d[0])) ? $d : null;
    }
    return $out;
}

function hours_list(): array
{
    $names = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    $out = [];
    foreach (hours() as $i => $d) $out[] = ['day' => $names[$i], 'open' => $d ? nice_time($d[0]) : null, 'close' => $d ? nice_time($d[1]) : null];
    return $out;
}

/* When a package can be booked and how long it blocks the calendar, in minutes: the first
   and last start time, and the block from the start, with the setup and drive time in it
   (the client's list, December 30, 2026; edited on each package). A package with sizes has
   one for each size, and without a size the last one counts. Null while a package has none:
   then the general rules under Hours do. */
const WHOLE_DAY = 1440; // a block that takes the entire day

function book_rule(?array $package, ?int $size): ?array
{
    $all = json_decode((string) ($package['book_rules'] ?? ''), true);
    if (!is_array($all) || !$all) return null;
    $r = count($all) === 1 ? $all[0] : ($all[$size ?? count($all) - 1] ?? null);
    return is_array($r) && count($r) === 3 ? ['from' => minutes($r[0]), 'until' => minutes($r[1]), 'block' => (int) $r[2]] : null;
}

/* What the calendar has to know about a shoot: its length, its first and last start time
   and its block. */
function slot_of(array $service, ?array $package, ?int $size): array
{
    return ['minutes' => max(30, (int) ($package['duration_minutes'] ?? 0) ?: (int) $service['duration_minutes']), 'web' => is_web($service)]
        + (book_rule($package, $size) ?? ['from' => null, 'until' => null, 'block' => null]);
}

/* The same for an order: with the length and the block it was booked with. */
function slot_of_booking(array $b): array
{
    $p = row('SELECT p.book_rules, c.sizes FROM packages p JOIN categories c ON c.id = p.category_id WHERE p.id = ?', [(int) ($b['package_id'] ?? 0)]);
    $size = $p ? array_search((string) $b['size_label'], lines_of($p['sizes']), true) : false;
    $rule = book_rule($p, $size === false ? null : $size) ?? ['from' => null, 'until' => null];
    return ['minutes' => (int) $b['duration_minutes'], 'web' => is_web($b), 'block' => isset($b['block_minutes']) ? (int) $b['block_minutes'] : null] + $rule;
}

/* How long a booking keeps the calendar, in minutes from its start. Without a block of its
   own, a shoot keeps the hours set under Hours, or its length and the travel time when that
   is more. A website's first meeting, a call, only keeps its own time. */
function kept_minutes(array $slot): int
{
    if ($slot['block'] !== null) return $slot['block'];
    $own = $slot['minutes'] + max(0, (int) setting('buffer_minutes', '30'));
    return $slot['web'] ? $own : max($own, (int) setting('block_minutes', '360'));
}

/* Bookings that take up time from $from to $to, by day, as [start, end]; one that takes the
   entire day from midnight to midnight. An online payment that was started keeps its time
   until release_stale_holds() has stopped it, so nobody else can take it in between. */
function busy_days(string $from, string $to, ?int $ignore_id = null): array
{
    $list = rows(
        "SELECT id, day, start_time, duration_minutes, block_minutes, kind FROM bookings
          WHERE day >= ? AND day <= ? AND status IN ('pending', 'confirmed')
            AND (hold_until IS NULL OR status = 'confirmed' OR hold_until > ?
                 OR (payment_method IN ('card', 'ach', 'paypal') AND payment_status IN ('unpaid', 'pending', 'verifying', 'failed')))
          ORDER BY day, start_time",
        [$from, $to, now_utc()]
    );
    $out = [];
    foreach ($list as $b) {
        if ($ignore_id && (int) $b['id'] === $ignore_id) continue;
        $s = minutes($b['start_time']);
        $kept = kept_minutes(['minutes' => (int) $b['duration_minutes'], 'web' => is_web($b), 'block' => $b['block_minutes'] === null ? null : (int) $b['block_minutes']]);
        $out[$b['day']][] = $kept >= WHOLE_DAY ? [0, WHOLE_DAY] : [$s, $s + $kept];
    }
    return $out;
}

/* Would a booking at $t minutes run into one of $busy? One that takes the entire day needs
   a day without any other. */
function clashes(int $t, array $slot, array $busy): bool
{
    $kept = kept_minutes($slot);
    if ($kept >= WHOLE_DAY) return (bool) $busy;
    foreach ($busy as [$s, $e]) if ($t < $e && $t + $kept > $s) return true;
    return false;
}

/* The first and last start time on a weekday (0 is Sunday), or null when it's closed. The
   last one is the package's own; without it, the shoot ends by closing time. */
function start_range(int $weekday, array $slot): ?array
{
    $h = hours()[$weekday];
    if (!$h) return null;
    return [max(minutes($h[0]), $slot['from'] ?? 0), $slot['until'] ?? minutes($h[1]) - $slot['minutes']];
}

/* The hours of each weekday that matter for this booking, for the bar under the calendar:
   from its first start time to the end of what the last one keeps. */
function slot_hours(array $slot): array
{
    $out = [];
    foreach (hours() as $i => $h) {
        $r = start_range($i, $slot);
        if (!$r) { $out[$i] = null; continue; }
        $end = $slot['until'] === null ? minutes($h[1]) : $r[1] + ($slot['block'] >= WHOLE_DAY ? $slot['minutes'] : (int) $slot['block']);
        $out[$i] = [hm($r[0]), hm(min(WHOLE_DAY, max($end, $r[0] + 60)))];
    }
    return $out;
}

/* Start times on $date, inside the package's own times and around $busy. */
function day_times(DateTimeImmutable $date, array $slot, array $busy): array
{
    $range = start_range((int) $date->format('w'), $slot);
    if (!$range) return [];
    $now = now_local();
    $earliest = $now->modify('+' . max(0, (int) setting('lead_hours', '48')) . ' hours');
    $latest = $now->setTime(23, 59)->modify('+' . max(1, (int) setting('window_days', '90')) . ' days');
    if ($date > $latest) return [];

    $step = max(15, (int) setting('slot_minutes', '30'));
    $times = [];
    for ($t = $range[0]; $t <= $range[1]; $t += $step) {
        if ($date->setTime(intdiv($t, 60), $t % 60) < $earliest || clashes($t, $slot, $busy)) continue;
        $times[] = hm($t);
    }
    return $times;
}

/* Start times still open on $day. */
function open_times(string $day, array $slot, ?int $ignore_id = null): array
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, business_tz());
    if (!$date || $date->format('Y-m-d') !== $day) return [];
    if (row('SELECT id FROM blocked_dates WHERE day = ?', [$day])) return [];
    return day_times($date, $slot, busy_days($day, $day, $ignore_id)[$day] ?? []);
}

/* A month ("YYYY-MM"): the open times of every day, and what is booked on the days that
   could be chosen, as [from, to]. Only times, never whose booking it is. */
function open_month(string $month, array $slot): array
{
    $out = ['days' => [], 'busy' => []];
    $first = DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01', business_tz());
    if (!$first) return $out;
    $last = $first->format('Y-m-t');
    $off = array_column(rows('SELECT day FROM blocked_dates WHERE day >= ? AND day <= ?', [$first->format('Y-m-d'), $last]), 'day');
    $busy = busy_days($first->format('Y-m-d'), $last);
    $hours = slot_hours($slot);
    $whole = kept_minutes($slot) >= WHOLE_DAY;
    for ($date = $first; $date->format('Y-m-d') <= $last; $date = $date->modify('+1 day')) {
        $day = $date->format('Y-m-d');
        if (in_array($day, $off, true)) continue;
        $list = $busy[$day] ?? [];
        $times = day_times($date, $slot, $list);
        if ($times) $out['days'][$day] = $times;
        if (!$list || (!$times && !day_times($date, $slot, []))) continue;
        [$open, $close] = array_map('minutes', $hours[(int) $date->format('w')]);
        $close = max($close, start_range((int) $date->format('w'), $slot)[1] + kept_minutes($slot)); // what the last start time would keep
        $spans = [];
        foreach ($list as [$s, $e]) {
            if (!$whole && ($e <= $open || $s >= $close)) continue; // nothing to do with this booking
            $n = count($spans);
            if ($n && $s <= $spans[$n - 1][1]) $spans[$n - 1][1] = max($e, $spans[$n - 1][1]);
            else $spans[] = [$s, $e];
        }
        if ($spans) $out['busy'][$day] = array_map(fn($x) => [hm($x[0]), hm(min(WHOLE_DAY, $x[1]))], $spans);
    }
    return $out;
}

/* A block in words: "4 hours", "the entire day". */
function block_words(int $minutes): string
{
    if ($minutes >= WHOLE_DAY) return 'the entire day';
    $h = rtrim(rtrim(number_format($minutes / 60, 2), '0'), '.');
    return $h . ($h === '1' ? ' hour' : ' hours');
}

/* A package's rules in words, one line for each size. */
function rules_words(?string $json): array
{
    $out = [];
    foreach (json_decode((string) $json, true) ?: [] as $r) $out[] = is_array($r) ? nice_time($r[0]) . ' to ' . nice_time($r[1]) . ', blocks ' . block_words((int) $r[2]) : 'general rules';
    return $out;
}

/* Runs $fn while no other request can create a booking, so two people can't take
   the same time. */
function with_booking_lock(callable $fn)
{
    return with_lock('booking', $fn);
}

/* Runs $fn while no other request holds the lock called $name (booking, invoice or
   payment), inside one database transaction. Don't nest these. */
function with_lock(string $name, callable $fn)
{
    $pdo = db();
    if (db_driver() === 'mysql') {
        $got = (int) $pdo->query("SELECT GET_LOCK('cdi_" . preg_replace('/\W/', '', $name) . "', 10)")->fetchColumn();
        if ($got !== 1) throw new RuntimeException('Busy, try again');
        try { return $fn(); }
        finally { $pdo->query("SELECT RELEASE_LOCK('cdi_" . preg_replace('/\W/', '', $name) . "')"); }
    }
    if (db_driver() === 'pgsql') {
        $key = ['booking' => 424242, 'invoice' => 424243, 'payment' => 424244][$name] ?? 424249;
        $pdo->beginTransaction();
        try {
            $pdo->query('SELECT pg_advisory_xact_lock(' . $key . ')'); // held until commit or rollback
            $out = $fn();
            $pdo->commit();
            return $out;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $out = $fn();
        $pdo->exec('COMMIT');
        return $out;
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

/* ---------- prices ---------- */
/* Works out what a set of choices costs. Throws InvalidArgumentException with a message
   for the customer when a choice isn't valid. */
function price_choices(array $in): array
{
    $service = service_row((string) ($in['service'] ?? ''));
    if (!$service) throw new InvalidArgumentException('Choose a service.');

    $cats = rows('SELECT * FROM categories WHERE service_id = ? AND active = 1 ORDER BY sort, id', [$service['id']]);
    $catIds = array_map(fn($c) => (int) $c['id'], $cats);
    $hasPackages = $catIds && row('SELECT id FROM packages WHERE active = 1 AND category_id IN (' . implode(',', $catIds) . ') LIMIT 1');

    $package = null;
    $category = null;
    $items = [];
    $unknown = false;
    $size = null;
    $sizeLabel = null;

    if ($hasPackages) {
        $package = row('SELECT * FROM packages WHERE id = ? AND active = 1', [(int) ($in['package'] ?? 0)]);
        if (!$package || !in_array((int) $package['category_id'], $catIds, true)) throw new InvalidArgumentException('Choose a package.');
        foreach ($cats as $c) if ((int) $c['id'] === (int) $package['category_id']) $category = $c;
        $sizes = lines_of($category['sizes'] ?? '');
        if ($sizes) {
            $size = filter_var($in['size'] ?? null, FILTER_VALIDATE_INT);
            if ($size === false || $size === null || !isset($sizes[$size])) throw new InvalidArgumentException('Choose the property size.');
            $sizeLabel = $sizes[$size];
        }
        $tiers = tiers_of($package['tiers']);
        $cents = $tiers !== null && $size !== null ? ($tiers[$size] ?? null) : ($package['price_cents'] === null ? null : (int) $package['price_cents']);
        if ($cents === null) $unknown = true;
        $items[] = ['label' => $package['full_name'] . ($sizeLabel ? ', ' . $sizeLabel : ''), 'cents' => $cents, 'kind' => 'package'];

        $want = array_diff(array_unique(array_map('intval', (array) ($in['addons'] ?? []))), included_addons($package)); // what the package has isn't charged again
        if ($want) {
            $list = rows('SELECT * FROM addons WHERE active = 1 AND category_id = ? ORDER BY sort, id', [$package['category_id']]);
            $valid = [];
            foreach ($list as $a) $valid[(int) $a['id']] = $a;
            foreach ($want as $id) {
                if (!isset($valid[$id])) throw new InvalidArgumentException('One of the add ons is no longer available. Check your choices.');
                $a = $valid[$id];
                $t = tiers_of($a['tiers']);
                $c = $t !== null && $size !== null ? ($t[$size] ?? null) : ($a['price_cents'] === null ? null : (int) $a['price_cents']);
                if ($c === null) $unknown = true;
                $items[] = ['label' => $a['name'] . ($t !== null && $sizeLabel ? ', ' . $sizeLabel : ''), 'cents' => $c, 'kind' => 'addon'];
            }
        }
        if (($in['monthly'] ?? null) === true && ($m = monthly_item($package))) $items[] = $m;
    } else {
        $unknown = true;
        $items[] = ['label' => $service['name'], 'cents' => null, 'kind' => 'service'];
    }

    // Travel: the order page doesn't ask where the shoot is (the client's decision, December
    // 29, 2026), so every order has its final price at booking. A ZIP code listed on an area
    // adds that area's fee; anywhere else the owner can add one on the order. A website has
    // none: the first meeting is a call.
    $web = is_web($service);
    $zip = substr(preg_replace('/[^0-9]/', '', (string) ($in['zip'] ?? '')), 0, 5); // 32137-1234 is in 32137
    $area = null;
    if ($zip !== '' && !$web) {
        foreach (rows('SELECT * FROM areas WHERE active = 1 ORDER BY sort, id') as $a) {
            if (in_array($zip, preg_split('/[^0-9]+/', (string) $a['zips']), true)) { $area = $a; break; }
        }
    }
    $travel = (int) ($area['fee_cents'] ?? 0);

    $subtotal = 0;
    foreach ($items as $it) $subtotal += (int) $it['cents'];

    // the thank you coupon, typed with the details
    $coupon = null;
    $code = is_string($in['coupon'] ?? null) ? coupon_clean($in['coupon']) : '';
    if ($code !== '') {
        $text = fn(string $k) => is_string($in[$k] ?? null) ? $in[$k] : '';
        $why = coupon_problem($code, $text('email'), $text('phone'));
        $off = $why === '' && !$unknown ? (int) round($subtotal * coupon_percent() / 100) : 0;
        if ($off > 0) {
            $items[] = ['label' => 'Coupon ' . $code . ', ' . coupon_percent() . '% off', 'cents' => -$off, 'kind' => 'coupon'];
            $subtotal -= $off;
        }
        $coupon = ['code' => $code, 'ok' => $why === '', 'error' => $why, 'percent' => $why === '' ? coupon_percent() : null, 'off' => $off];
    }

    return [
        'coupon' => $coupon,
        'service' => $service,
        'package' => $package,
        'size_label' => $sizeLabel,
        'items' => $items,
        'area_name' => (string) ($area['name'] ?? ''),
        'subtotal' => $subtotal,
        'travel' => $travel,
        'total' => $unknown ? null : $subtotal + $travel,
        'slot' => slot_of($service, $package, $size),
    ];
}

/* The travel fee's line, with the area when the ZIP code named one. */
function travel_label(array $b): string { return 'Travel fee' . ((string) ($b['area_name'] ?? '') !== '' ? ', ' . $b['area_name'] : ''); }

/* ---------- creating a booking ---------- */
function create_booking(array $in): array
{
    $priced = price_choices($in);
    if ($priced['coupon'] && !$priced['coupon']['ok']) throw new InvalidArgumentException($priced['coupon']['error']);
    $web = is_web($priced['service']);

    // a service without a date and time gets them later, on the order
    $timed = order_timed($priced['service'], $in);
    $day = $timed ? (string) ($in['date'] ?? '') : '';
    $time = $timed ? (string) ($in['time'] ?? '') : '';
    if ($timed && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || !preg_match('/^\d{2}:\d{2}$/', $time))) throw new InvalidArgumentException('Choose a date and time.');

    $name = clean($in['name'] ?? '', 160);
    $email = strtolower(clean($in['email'] ?? '', 190));
    $phone = clean($in['phone'] ?? '', 40);
    $street = clean($in['street'] ?? '', 200);
    $city = clean($in['city'] ?? '', 120);
    $state = strtoupper(clean($in['state'] ?? '', 40));
    $zip = clean($in['zip'] ?? '', 10);
    if ($name === '') throw new InvalidArgumentException('Enter your name.');
    if (!valid_email($email)) throw new InvalidArgumentException('Enter a valid email address.');
    if (strlen(preg_replace('/\D/', '', $phone)) < 10) throw new InvalidArgumentException('Enter a phone number we can reach you on.');
    if (!in_array($state, US_STATES, true)) $state = '';
    if ($street === '' || $city === '' || $state === '') throw new InvalidArgumentException($web ? 'Enter your business address.' : 'Enter the shoot address.');
    if (!preg_match('/^\d{5}(-\d{4})?$/', $zip)) throw new InvalidArgumentException('Enter a 5 digit ZIP code.');
    $about = $web ? web_from($in) : null;
    // The agreement is signed with every order. While a part of the price isn't final, it
    // says "To be confirmed" in the place of the amount.
    $sig = ($priced['total'] === null || $priced['total'] > 0) && agreement_for_quote($in, $priced, null) ? signature_from($in, true, $web) : null;

    // the box before the last button, for every way to pay. The page from before December 29,
    // 2026 had two, for the website and the payment policies: until the new one is live, both count.
    $title = AGREEMENTS[$web ? 'web' : 'shoot']['name'];
    $ticked = fn(string $k) => is_array($in['policies'] ?? null) && ($in['policies'][$k] ?? null) === true;
    if (!$ticked('agreement') && !($ticked('website') && $ticked('payment'))) throw new InvalidArgumentException('Tick that you have viewed, signed and agree with the terms in the ' . $title . ' first.');

    $pay = pay_options();
    // The website from before December 31, 2026 offers "We contact you to pay" while nothing
    // can be paid online: those orders keep coming in. The new one never sends it.
    $pay['invoice'] = !($pay['card'] || $pay['ach'] || $pay['paypal']);
    $method = (string) ($in['payment'] ?? '');
    $contact = $method === 'contact'; // booked without paying: the owner contacts them about it
    if ($contact && !contact_for($priced['service']['slug'])) throw new InvalidArgumentException('Pay Later – We Will Contact You is only for construction progress and web development. Choose another way to pay.');
    $later = $method === 'paylater';
    if ($later && !paylater_for($priced['service']['slug'])) throw new InvalidArgumentException('Book now, pay later is only for residential real estate. Choose another way to pay.');
    if ($later && clean($in['company'] ?? '', 160) === '') throw new InvalidArgumentException('Enter the name of your brokerage.');
    if ($later) { // it takes a time in the calendar without a payment, so nobody can fill the calendar with it
        $mine = fn(string $what, array $args = []) => (int) row("SELECT COUNT(*) AS n FROM bookings WHERE (email = ? OR phone = ?) AND $what", array_merge([$email, $phone], $args))['n'];
        $open = $mine("payment_method = 'paylater' AND status IN ('pending', 'confirmed') AND payment_status <> 'paid'");
        if ($open >= PAYLATER_OPEN && $open >= ($mine("payment_status = 'paid'") ? PAYLATER_OPEN_KNOWN : PAYLATER_OPEN) || rate_limited('paylater', 10, 86400)) {
            throw new InvalidArgumentException('You already have unpaid orders with Book now, pay later. Choose another way to pay, or call us at ' . setting('phone', '') . '.');
        }
    }
    if (!$contact && ($priced['total'] === null || $priced['total'] <= 0)) $method = $later ? 'paylater' : 'invoice'; // the price is confirmed first, then invoiced
    elseif (!isset(PAY_WAYS[$method]) || !$pay[$method]) throw new InvalidArgumentException('Choose how you would like to pay.');
    $plan = ($in['plan'] ?? '') === 'deposit' && !in_array($method, ['invoice', 'paylater', 'contact'], true) && $priced['total'] !== null && deposit_percent($web) > 0 ? 'deposit' : 'full';
    $net30 = $method === 'invoice' && ($in['terms'] ?? '') === 'net30' && $pay['net30'];
    $ein = clean($in['ein'] ?? '', 20);
    if ($ein !== '' && !preg_match('/^\d{2}-?\d{7}$/', $ein)) throw new InvalidArgumentException('Enter the EIN as 9 digits, like 12-3456789, or leave it empty.');
    if ($net30 && clean($in['company'] ?? '', 160) === '') throw new InvalidArgumentException('Enter your company name to ask for Net 30.');

    // who the invoice goes to, when that isn't the person who booked
    $bill_email = strtolower(clean($in['bill_email'] ?? '', 190));
    if ($method !== 'invoice' || $bill_email === $email) $bill_email = '';
    if ($bill_email !== '' && !valid_email($bill_email)) throw new InvalidArgumentException('Enter a valid billing email address, or leave it empty.');
    $wish = (string) ($in['payment'] ?? '');
    $wish = $priced['total'] === null && isset(WISH_WAYS[$wish]) && $pay[$wish] ? $wish : null;

    // Sales tax comes from Stripe Tax and the address. The amount must be the one the
    // customer saw: if a price changed meanwhile, they look at it again first.
    $tax = $priced['total'] === null ? null : tax_for(array_map(fn($l) => [$l[0], (int) $l[1]], price_lines_of($priced)), ['street' => $street, 'city' => $city, 'state' => $state, 'zip' => $zip], $web);
    $total = $priced['total'] === null ? null : $priced['total'] + (int) ($tax['cents'] ?? 0);
    $seen = $in['expect'] ?? null; // null when the page said "to confirm", and that is in the agreement they signed
    if (array_key_exists('expect', $in) && ($seen === null ? null : (int) $seen) !== $total) {
        throw new PriceChanged($total === null ? 'Part of the price has to be confirmed first. Check it, then place your order again.' : 'The total is now ' . money($total) . '. Check it, then place your order again.');
    }

    $now = now_utc();
    $data = [
        'ref' => 'CDI-' . random_code(6),
        'token' => bin2hex(random_bytes(16)),
        'service_id' => (int) $priced['service']['id'],
        'service_name' => $priced['service']['name'],
        'kind' => $web ? 'web' : 'shoot',
        'web' => $about ? json_encode($about, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        'package_id' => $priced['package'] ? (int) $priced['package']['id'] : null,
        'package_name' => $priced['package']['full_name'] ?? null,
        'size_label' => $priced['size_label'],
        'items' => json_encode($priced['items'], JSON_UNESCAPED_UNICODE),
        'day' => $day,
        'start_time' => $time,
        'duration_minutes' => $priced['slot']['minutes'],
        'block_minutes' => $priced['slot']['block'],
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'company' => clean($in['company'] ?? '', 160),
        'street' => $street,
        'unit' => clean($in['unit'] ?? '', 60),
        'city' => $city,
        'state' => $state,
        'zip' => $zip,
        'details' => clean($in['details'] ?? '', 3000),
        'area_name' => $priced['area_name'],
        'subtotal_cents' => $priced['subtotal'],
        'travel_fee_cents' => $priced['travel'],
        'tax_cents' => $tax['cents'] ?? null,
        'tax_calc_id' => $tax['id'] ?? null,
        'total_cents' => $total,
        'payment_method' => $method,
        'pay_plan' => $plan,
        'deposit_cents' => $plan === 'deposit' ? deposit_of((int) $total, $web) : null,
        'po_number' => $method === 'invoice' ? clean($in['po'] ?? '', 80) : null,
        'company_ein' => $method === 'invoice' ? $ein : null,
        'bill_email' => $bill_email ?: null,
        'bill_address' => $method === 'invoice' ? (clean($in['bill_address'] ?? '', 400) ?: null) : null,
        'pay_wish' => $wish,
        'terms_status' => $net30 ? 'requested' : null,
        'terms' => $later ? 'paylater' : 'standard',
        'request_id' => preg_match('/^[A-Za-z0-9-]{16,64}$/', (string) ($in['request_id'] ?? '')) ? (string) $in['request_id'] : null,
        'payment_status' => $contact ? 'discuss' : 'unpaid',
        // both ways to pay later confirm the booking right away;
        // everything else waits for money, a price or the owner
        'status' => $contact || ($total !== null && $later) ? 'confirmed' : 'pending',
        'hold_until' => in_array($method, HELD_WAYS, true) ? gmdate('Y-m-d H:i:s', time() + HOLD_SECONDS) : null,
        'created_at' => $now,
        'updated_at' => $now,
    ];

    $id = with_booking_lock(function () use ($data, $timed, $day, $time, $priced, $sig) {
        if ($timed && !in_array($time, open_times($day, $priced['slot']), true)) {
            throw new InvalidArgumentException('That time was just taken or is no longer open. Please choose another time.');
        }
        for ($i = 0; $i < 5; $i++) {
            if (!row('SELECT id FROM bookings WHERE ref = ?', [$data['ref']])) break;
            $data['ref'] = 'CDI-' . random_code(6);
        }
        $id = insert('bookings', $data);
        try {
            // with the company name as it was on the agreement: a brokerage typed at the payment comes after
            if ($sig) agreement_client_signs(array_merge(booking_by_id($id), $sig['company'] !== null ? ['company' => $sig['company']] : []), $sig);
        } catch (Throwable $e) { // never an order without its signature
            q('DELETE FROM bookings WHERE id = ?', [$id]);
            throw $e;
        }
        return $id;
    });

    $b = booking_by_id($id);
    log_event($id, 'created', 'Ordered online, ' . ($b['total_cents'] === null ? 'price to confirm' . ($wish ? ', would like to pay by ' . WISH_WAYS[$wish] : '') : 'paying by ' . lcfirst(pay_way_label($method)) . ($plan === 'deposit' ? ', ' . deposit_percent($web) . '% ' . ($web ? 'first payment' : 'deposit') : '') . ($net30 ? ', asked for Net 30' : '')) . '.');
    log_event($id, 'policies', $name . ' ticked ' . ($ticked('agreement') ? '"I have viewed, signed and agree with the terms in the ' . $title . '".'
        : '"I have read and agree to the website policies" and "I have read and agree to the payment policies".'));
    if ($priced['coupon'] && $priced['coupon']['off'] > 0) log_event($id, 'coupon', 'Used the coupon ' . $priced['coupon']['code'] . ': ' . money($priced['coupon']['off']) . ' off.');
    if ($tax && $tax['cents'] === null) log_event($id, 'attention', 'Sales tax couldn\'t be worked out for this order, so none was added.');
    $b = contact_for_booking($b);
    crm_sync($id);
    return booking_by_id($id);
}

/* The price changed between showing the order and placing it. */
final class PriceChanged extends InvalidArgumentException {}

/* The same order sent again by the same browser (a double click, or a lost connection):
   the booking it already made, or null. */
function booking_by_request(string $request_id): ?array
{
    if (!preg_match('/^[A-Za-z0-9-]{16,64}$/', $request_id)) return null;
    return row('SELECT * FROM bookings WHERE request_id = ? AND created_at >= ? ORDER BY id DESC LIMIT 1', [$request_id, gmdate('Y-m-d H:i:s', time() - 7200)]);
}

function booking_by_id(int $id): ?array { return row('SELECT * FROM bookings WHERE id = ?', [$id]); }

function booking_by_ref(string $ref, string $token): ?array
{
    $b = row('SELECT * FROM bookings WHERE ref = ?', [strtoupper($ref)]);
    return $b && hash_equals($b['token'], $token) ? $b : null;
}

/* After a booking is saved: starts its payment, or makes its invoice, and sends the
   emails. Returns what the page does next: client_secret and amount (pay on the page with
   Stripe's fields), redirect (go to Stripe's or PayPal's page), link (what a QR code opens
   on a phone, to pay there), or none of them (finished). */
function after_booking(array $b, bool $in_page = false, bool $scan = false): array
{
    $id = (int) $b['id'];
    if ($scan && $b['payment_method'] === 'card') {
        // the code opens Stripe's own page for this order; time and page run out together
        $session = stripe_checkout_for($b);
        update('bookings', $id, ['stripe_session_id' => $session['id'], 'payment_status' => 'pending', 'hold_until' => gmdate('Y-m-d H:i:s', time() + SCAN_SECONDS), 'updated_at' => now_utc()]);
        log_event($id, 'checkout', 'Customer asked for a QR code, to pay ' . money(booking_due_now($b), true) . ' on a phone.');
        return ['redirect' => null, 'link' => $session['url']];
    }
    if (in_array($b['payment_method'], ['card', 'ach'], true)) {
        if ($in_page) {
            $intent = stripe_intent_for($b);
            update('bookings', $id, ['stripe_session_id' => $intent['id'], 'payment_status' => 'pending', 'updated_at' => now_utc()]);
            return ['redirect' => null, 'client_secret' => $intent['client_secret'], 'amount' => (int) $intent['amount']];
        }
        $session = stripe_checkout_for($b);
        update('bookings', $id, ['stripe_session_id' => $session['id'], 'payment_status' => 'pending', 'updated_at' => now_utc()]);
        return ['redirect' => $session['url']];
    }
    if ($b['payment_method'] === 'paypal') {
        [$order, $url] = paypal_order_for($b, booking_due_now($b));
        update('bookings', $id, ['paypal_order_id' => $order, 'payment_status' => 'pending', 'updated_at' => now_utc()]);
        return ['redirect' => $url];
    }
    if ($b['payment_method'] === 'transfer') {
        notify_booking(await_transfer($b));
        return ['redirect' => null];
    }
    $inv = null;
    // no invoice while the payment still has to be discussed
    if ($b['total_cents'] !== null && (int) $b['total_cents'] > 0 && $b['terms_status'] !== 'requested' && !to_discuss($b)) {
        try {
            $inv = create_invoice($b);
            $b = booking_by_id($id);
        } catch (Throwable $e) {
            log_event($id, 'invoice_failed', 'Could not make the invoice: ' . $e->getMessage());
            run_note('invoice_create', 'booking:' . $id, ['booking' => $b], 'failed', '', $e->getMessage());
        }
    }
    notify_booking($b, $inv);
    return ['redirect' => null];
}

/* The next step of an order that was sent twice: the payment it already has. */
function resume_booking(array $b, bool $scan = false): array
{
    $pay = (string) $b['stripe_session_id'];
    if ($b['status'] === 'pending' && in_array($b['payment_method'], ['card', 'ach'], true)) {
        if (str_starts_with($pay, 'pi_')) {
            $pi = stripe('GET', 'payment_intents/' . rawurlencode($pay));
            return ['redirect' => null, 'client_secret' => $pi['client_secret'], 'amount' => (int) $pi['amount']];
        }
        if (str_starts_with($pay, 'cs_')) {
            $url = stripe('GET', 'checkout/sessions/' . rawurlencode($pay))['url'] ?? null;
            return $scan ? ['redirect' => null, 'link' => $url] : ['redirect' => $url];
        }
    }
    if ($b['status'] === 'pending' && $b['payment_method'] === 'paypal' && $b['paypal_order_id']) {
        [$order, $url] = paypal_order_for($b, booking_due_now($b));
        update('bookings', (int) $b['id'], ['paypal_order_id' => $order, 'updated_at' => now_utc()]);
        return ['redirect' => $url];
    }
    return ['redirect' => null];
}

/* Does the customer pay after the shoot? Book now, pay later, or Net 30 the owner approved. */
function is_pay_after(array $b): bool { return $b['payment_method'] === 'paylater' || ($b['terms_status'] ?? '') === 'approved'; }

/* Makes a new invoice for the booking and emails it. Used from the admin. A booking that
   is paid later is confirmed by it; any other one once the invoice is paid. */
function issue_invoice(array $b, string $by): array
{
    if ($b['payment_status'] === 'paid' && $b['total_cents'] !== null && ($inv = current_invoice($b)) && (int) $inv['total_cents'] === (int) $b['total_cents']) {
        throw new InvalidArgumentException('This booking is already paid.');
    }
    if (($b['terms_status'] ?? '') === 'requested') throw new InvalidArgumentException('This customer asked for Net 30. Approve or decline that first; the invoice then goes out by itself.');
    $inv = create_invoice($b, $by);
    $b = booking_by_id((int) $b['id']);
    $refs = ['booking' => $b, 'invoice' => (int) $inv['id']];
    $sent = null;
    if ($b['status'] === 'pending' && is_pay_after($b)) {
        update('bookings', (int) $b['id'], ['status' => 'confirmed', 'hold_until' => null, 'updated_at' => now_utc()]);
        $b = booking_by_id((int) $b['id']);
        // the confirmation carries the invoice
        $sent = send_confirmation_now($b, $inv);
        if ($sent) run_note('invoice_send', 'invoice:' . (int) $inv['id'], $refs, 'successful', 'Included in the booking confirmation email.', '', mail_last_id());
    }
    $sent ??= $inv['status'] !== 'paid' && auto_now('invoice_send', 'invoice:' . (int) $inv['id'], $refs);
    crm_sync((int) $b['id']);
    return [booking_by_id((int) $b['id']), $inv, $sent];
}

/* Records a payment. A booking is confirmed once its deposit, or everything, is paid, and
   the customer gets the booking confirmation or a receipt. $amount defaults to what is
   still owed. $reference (Stripe's or PayPal's payment id, a check number) makes sure one
   payment is never counted twice. What arrived is what counts: less than the total or the
   deposit leaves the rest owed. */
function mark_paid(array $b, string $how, string $reference = '', ?int $amount = null, bool $email = true, string $by = ''): array
{
    $id = (int) $b['id'];
    $b = booking_by_id($id) ?? $b;
    $first = $b['status'] === 'pending'; // waiting for its first payment
    $was = $b['payment_status'];
    if ($reference !== '' && row('SELECT id FROM payments WHERE booking_id = ? AND reference = ?', [$id, $reference])) return $b;
    $inv = current_invoice($b);
    if (!$inv && $b['total_cents'] !== null && (int) $b['total_cents'] > 0) {
        $inv = create_invoice($b, $by ?: 'the website', false);
        $b = booking_by_id($id);
    }
    $owed = $inv ? invoice_balance($inv) : (int) ($b['total_cents'] ?? 0);
    if ($amount === null) $amount = $owed;
    if ($amount <= 0) {
        if ($b['payment_status'] !== 'paid' && $owed <= 0) update('bookings', $id, ['payment_status' => 'paid', 'paid_at' => now_utc(), 'updated_at' => now_utc()]);
        return booking_by_id($id);
    }
    $p = record_payment($b, $amount, $how, $reference, '', $by);
    if ($p === null) return booking_by_id($id); // this payment was already counted
    $inv = $inv ? invoice_by_id((int) $inv['id']) : null;

    $full = !$inv || $inv['status'] === 'paid';
    $deposit = !$full && is_deposit($b) && (int) $inv['paid_cents'] >= (int) $b['deposit_cents'];
    $data = ['payment_status' => $full ? 'paid' : settled_status($b), 'updated_at' => now_utc()];
    if ($full) $data['paid_at'] = now_utc();
    if (($full || $deposit) && $b['status'] === 'pending') $data += ['status' => 'confirmed', 'hold_until' => null, 'pay_by' => null];
    // part of a transfer arrived: keep waiting for the rest
    if (!$full && !$deposit && $was === 'awaiting_transfer') $data['payment_status'] = 'awaiting_transfer';
    update('bookings', $id, $data);
    $left = $inv ? invoice_balance($inv) : 0;
    log_event($id, $full ? 'paid' : 'payment', 'Received ' . money($amount, true) . ' (' . $how . ')' . ($deposit && $first ? ', the deposit' : '')
        . ($inv ? ($full ? ', invoice ' . $inv['number'] . ' paid in full' : '. Still owed on ' . $inv['number'] . ': ' . money($left, true)) : '') . '.');
    if ($inv && $amount > $owed && $owed > 0) log_event($id, 'attention', 'The customer paid ' . money($amount - $owed, true) . ' more than was owed.');
    $b = booking_by_id($id);
    if ($full) tax_record($b);

    if ($b['status'] === 'cancelled') {
        // Paid after the time was released: the business sorts it out with the customer.
        log_event($id, 'attention', 'Payment arrived for a cancelled booking. Contact the customer.');
        notify_booking_alert('payment_problem', 'paid_cancelled:' . (int) $p['id'], $b, 'Payment for a cancelled booking: ' . money($amount, true) . ', ' . $b['ref'],
            'Money arrived for a cancelled booking', ['Booking ' . h($b['ref']) . ' was already cancelled when ' . h(money($amount, true)) . ' was paid. Contact the customer to rebook or refund.'],
            ['Amount' => money($amount, true) . ', ' . $p['method']]);
        sms_payment($b, 'payment:' . (int) $p['id'], false);
        crm_sync($id);
        return booking_by_id($id);
    }
    $refs = ['booking' => $b, 'invoice' => $inv ? (int) $inv['id'] : null];
    $receipt = 'payment:' . (int) $p['id'];
    if ($first && ($full || $deposit) && $email) {
        // an order just paid: the confirmation, and the business's new booking alert
        $mail = notify_booking($b, $inv);
        if ($mail) run_note('payment_receipt', $receipt, $refs, 'successful', 'Included in the booking confirmation email.', '', $mail);
        else auto_now('payment_receipt', $receipt, $refs, fn() => send_receipt_email($b, $inv, $p));
        if (!in_array($b['payment_method'], HELD_WAYS, true)) notify_payment($b, $inv, $p, $by); // that order was announced earlier
        else run_note('alert_payment_online', $receipt, $refs, 'successful', 'Included in the new order email.');
    } else {
        if ($email) auto_now('payment_receipt', $receipt, $refs, fn() => send_receipt_email($b, $inv, $p));
        notify_payment($b, $inv, $p, $by);
    }
    sms_payment($b, $receipt, $email, $by === '' || $by === 'the website'); // the texts, after the page is answered
    crm_sync($id);
    return booking_by_id($id);
}

/* What Stripe says about a payment made on the booking page (pi_...) or on Stripe's own
   page (cs_...), saved on the booking. Used when the customer comes back and to check
   unfinished payments; the webhook does the same when it arrives. */
function check_checkout(array $b, string $session_id): array
{
    if ($session_id === '' || $session_id !== $b['stripe_session_id']) return $b;
    if ($b['payment_status'] === 'paid' || !stripe_on()) return $b;
    try {
        if (str_starts_with($session_id, 'cs_')) {
            $s = stripe('GET', 'checkout/sessions/' . rawurlencode($session_id));
            if (($s['client_reference_id'] ?? '') !== $b['ref'] || empty($s['payment_intent'])) return $b;
            $session_id = (string) $s['payment_intent'];
        }
        return apply_intent($b, stripe('GET', 'payment_intents/' . rawurlencode($session_id)));
    } catch (Throwable $e) {
        error_log('Checkout check failed: ' . $e->getMessage());
    }
    return $b;
}

/* Saves a Stripe payment that succeeded or that the bank is still working on. */
function apply_intent(array $b, array $pi): array
{
    if (($pi['metadata']['booking_ref'] ?? '') !== $b['ref'] || strtolower((string) ($pi['currency'] ?? 'usd')) !== 'usd') return $b;
    if (($pi['status'] ?? '') === 'succeeded') return mark_paid($b, stripe_how($pi), (string) $pi['id'], (int) ($pi['amount_received'] ?? $pi['amount'] ?? 0));
    if (($pi['status'] ?? '') === 'processing') return mark_processing($b, (string) $pi['id']);
    if (($pi['status'] ?? '') === 'requires_action' && ($pi['next_action']['type'] ?? '') === 'verify_with_microdeposits') return mark_verifying($b, $pi);
    return $b;
}

/* Online payments that were started and never finished: once the time is no longer held,
   the payment is stopped and the booking cancelled (or recorded, if it was paid after
   all). Also flags bank transfers that never came. A few bookings at a time. */
function release_stale_holds(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $stale = rows("SELECT * FROM bookings WHERE status = 'pending' AND payment_method IN ('card', 'ach', 'paypal') AND payment_status IN ('unpaid', 'pending', 'verifying', 'failed')
                   AND hold_until IS NOT NULL AND hold_until < ? ORDER BY id LIMIT 5",
                  [gmdate('Y-m-d H:i:s', time() - 5 * 60)]);
    foreach ($stale as $b) {
        try {
            if ($b['payment_method'] === 'paypal') $now = paypal_capture($b);
            else {
                $now = check_checkout($b, (string) $b['stripe_session_id']);
                if ($now['payment_status'] === 'verifying' && (string) $now['hold_until'] > now_utc()) continue; // the bank account is being checked: the time stays held
                if ($now['status'] === 'pending') stripe_cancel_payment($b['stripe_session_id']);
            }
            if ($now['status'] !== 'pending') continue; // it was paid
        } catch (Throwable $e) {
            error_log('Stale hold check failed for ' . $b['ref'] . ': ' . $e->getMessage());
            continue;
        }
        expire_booking($b, ($now['payment_status'] === 'verifying' ? 'The code from the 1 cent bank deposit wasn\'t entered in time' : 'The payment wasn\'t finished in time') . ', so the booking was cancelled' . (has_day($b) ? ' and the time released.' : '.'));
    }
    $late = rows("SELECT * FROM bookings WHERE payment_status = 'awaiting_transfer' AND status <> 'cancelled' AND pay_by IS NOT NULL AND pay_by < ? ORDER BY id LIMIT 5", [now_local()->format('Y-m-d')]);
    foreach ($late as $b) {
        update('bookings', (int) $b['id'], ['payment_status' => 'expired', 'updated_at' => now_utc()]);
        log_event((int) $b['id'], 'attention', 'The bank transfer didn\'t arrive by ' . short_day($b['pay_by']) . '.');
        notify_booking_alert('payment_problem', 'transfer_late:' . (int) $b['id'] . ':' . $b['pay_by'], $b, 'Transfer not received: ' . $b['ref'] . ', ' . $b['name'], 'A bank transfer hasn\'t arrived',
            ['The transfer for booking ' . h($b['ref']) . ' was expected by ' . h(short_day($b['pay_by'])) . '. ' . (has_day($b) ? 'The time is still held: contact the customer, or cancel the booking to free it.' : 'The order is still open: contact the customer, or cancel it.') . ' If the money comes later, it\'s recorded as usual.']);
        crm_sync((int) $b['id']);
    }
}

/* A second look at Stripe, once an hour, in case one of its updates never reached us: bank
   payments that are on their way, and invoices paid on Stripe's page. Each payment is saved
   by its id once, so an update that comes later changes nothing. */
function recheck_payments(): int
{
    if (!stripe_on() || (int) setting_now('stripe_look_at', '0') > time() - 3000) return 0;
    save_setting('stripe_look_at', (string) time());
    if (setting_on('allow_ach')) ach_look();
    $open = rows("SELECT * FROM bookings WHERE status <> 'cancelled' AND stripe_session_id IS NOT NULL AND stripe_session_id <> ''
                  AND (payment_status IN ('processing', 'verifying') OR (status <> 'pending' AND payment_status IN ('unpaid', 'pending', 'overdue', 'failed', 'deposit_paid') AND updated_at > ?))
                  ORDER BY CASE WHEN payment_status IN ('processing', 'verifying') THEN 0 ELSE 1 END, updated_at DESC LIMIT 25", [gmdate('Y-m-d H:i:s', time() - 3 * 86400)]);
    $settled = 0;
    foreach ($open as $b) {
        try {
            $pid = (string) $b['stripe_session_id'];
            if (str_starts_with($pid, 'cs_')) {
                $s = stripe('GET', 'checkout/sessions/' . rawurlencode($pid));
                $pid = ($s['client_reference_id'] ?? '') === $b['ref'] ? (string) ($s['payment_intent'] ?? '') : '';
            }
            if ($pid === '') continue; // the page was opened, but nobody paid
            $pi = stripe('GET', 'payment_intents/' . rawurlencode($pid));
            $now = apply_intent($b, $pi);
            if (in_array($now['payment_status'], ['processing', 'verifying'], true) && in_array($pi['status'] ?? '', ['requires_payment_method', 'canceled'], true)) {
                $now = mark_failed($now, $pid, stripe_why($pi['last_payment_error'] ?? []), 'look:' . $pid, true);
            }
            if ($now['payment_status'] !== $b['payment_status']) $settled++;
        } catch (Throwable $e) {
            error_log('Payment check failed for ' . $b['ref'] . ': ' . $e->getMessage());
        }
    }
    return $settled;
}

/* Cancels an unpaid online order and frees its time. */
function expire_booking(array $b, string $why, bool $tell = true): void
{
    update('bookings', (int) $b['id'], ['status' => 'cancelled', 'payment_status' => 'expired', 'hold_until' => null, 'updated_at' => now_utc()]);
    log_event((int) $b['id'], 'released', $why);
    if ($tell) notify_cancelled_unpaid($b, $why);
    crm_sync((int) $b['id']);
}

/* A booking the website cancelled because it was never paid. */
function notify_cancelled_unpaid(array $b, string $why): void
{
    notify_booking_alert('booking_cancelled', 'cancelled:' . (int) $b['id'], $b, 'Booking cancelled, not paid: ' . $b['ref'] . ', ' . $b['name'],
        'Booking cancelled on the website', [h($why)]);
}

/* ---------- what the customer sees ---------- */
function booking_public(array $b): array
{
    $items = json_decode((string) $b['items'], true) ?: [];
    $web = is_web($b);
    if ($b['travel_fee_cents'] !== null && (int) $b['travel_fee_cents'] > 0) $items[] = ['label' => travel_label($b), 'cents' => (int) $b['travel_fee_cents']];
    elseif ($b['travel_fee_cents'] === null) $items[] = ['label' => travel_label($b), 'cents' => null];
    if ((int) ($b['tax_cents'] ?? 0) > 0) $items[] = ['label' => 'Sales tax', 'cents' => (int) $b['tax_cents']];
    $inv = current_invoice($b);
    $live = $b['status'] !== 'cancelled';
    $pay = pay_options();
    $paid = $inv ? (int) $inv['paid_cents'] : max(0, paid_so_far($b));
    $due = booking_due_now($b);
    $waiting = $live && $b['status'] === 'pending' && in_array($b['payment_method'], HELD_WAYS, true) && !in_array($b['payment_status'], ['paid', 'deposit_paid', 'processing'], true);
    $busy = in_array($b['payment_status'], ['processing', 'refunded', 'disputed'], true);
    // what is still owed can be paid here: an invoice, or the rest after a deposit
    $can_owe = $live && !$waiting && !$busy && $due > 0 && ($inv || $b['payment_status'] === 'awaiting_transfer' || $b['payment_status'] === 'expired' || $b['payment_status'] === 'failed');
    $bank = $live && in_array($b['payment_status'], ['awaiting_transfer', 'expired'], true) ? transfer_of($b) : null;
    $check = $waiting ? bank_check_of($b) : null;
    return [
        'ref' => $b['ref'],
        'status' => $b['status'],
        'payment_status' => $b['payment_status'],
        'payment_label' => pay_state($b),
        'payment_method' => $b['payment_method'],
        'payment_way' => pay_way_label($b['payment_method']),
        'pay_wish' => $b['total_cents'] === null && $b['pay_wish'] ? WISH_WAYS[$b['pay_wish']] ?? null : null,
        'plan' => $b['pay_plan'],
        'deposit' => is_deposit($b) ? money((int) $b['deposit_cents'], true) : null,
        'deposit_paid' => is_deposit($b) && $paid >= (int) $b['deposit_cents'],
        'paid_total' => money($paid, true),
        'due_now' => $due > 0 ? money($due, true) : null,
        'terms' => ['request' => $b['terms_status'] ?? null, 'net30' => ($b['terms'] ?? '') === 'net30', 'later' => $b['payment_method'] === 'paylater', 'days' => paylater_days()],
        'confirmed' => $b['status'] === 'confirmed',
        // the agreement: to sign here, or the signed copy to open
        'agreement' => $live ? agreement_public($b) : null,
        'delivery' => $b['status'] === 'completed' ? (string) $b['delivery_url'] : '',
        'service' => $b['service_name'],
        'package' => $b['package_name'],
        'size' => $b['size_label'],
        // without a date yet: what happens instead
        'date' => has_day($b) ? nice_date($b['day']) : null,
        'time' => has_day($b) ? nice_time($b['start_time']) : null,
        'plan' => has_day($b) ? '' : plan_words($b),
        'address' => booking_address($b),
        'name' => $b['name'],
        'email' => $b['email'],
        // a website order: how the first meeting happens, and whether the rest waits for the launch
        'kind' => $web ? 'web' : 'shoot',
        'meeting' => $web ? ['say' => meeting_way($b)[0], 'link' => $live ? meeting_way($b)[1] : ''] : null,
        'rest_open' => $web && rest_open($inv),
        'bill_email' => $b['bill_email'],
        'items' => array_map(fn($i) => ['label' => $i['label'], 'amount' => ($i['kind'] ?? '') === 'monthly' ? MONTHLY_SAYS : ($i['cents'] === null ? 'To be confirmed' : money((int) $i['cents']))], $items),
        'total' => $b['total_cents'] === null ? null : money((int) $b['total_cents']),
        'invoice' => $inv ? [
            'number' => $inv['number'],
            'issued' => short_day($inv['issued_on']),
            'due' => due_day($inv),
            'state' => invoice_state($inv),
            'state_label' => invoice_state_label($inv),
            'total' => money((int) $inv['total_cents'], true),
            'paid' => money((int) $inv['paid_cents'], true),
            'balance' => money(invoice_balance($inv), true),
            'owed' => invoice_balance($inv) > 0,
            'sent' => !empty($inv['sent_at']),
            'pdf' => invoice_pdf_link($b),
        ] : null,
        'pay_note' => $live && $inv && invoice_balance($inv) > 0 ? trim((string) setting('pay_instructions', '')) : '',
        // paying online for what is owed, or finishing an order's payment
        'can_pay' => $waiting,
        // the 1 cent deposit: where its code is entered, and until when the order waits for it
        'bank_check' => $check ? ['url' => $check['url'], 'until' => $b['hold_until'] ? short_day((new DateTimeImmutable($b['hold_until'], new DateTimeZone('UTC')))->setTimezone(business_tz())->format('Y-m-d')) : ''] : null,
        'pay_ways' => $waiting || $can_owe ? array_values(array_filter([
            $pay['card'] || $pay['ach'] ? 'card' : null,
            $pay['paypal'] ? 'paypal' : null,
        ])) : [],
        'pay_bank' => $pay['ach'],
        'transfer' => $bank ? [
            'amount' => money((int) $bank['amount'], true),
            'reference' => $bank['reference'],
            'by' => $b['pay_by'] ? short_day($b['pay_by']) : '',
            'accounts' => $bank['accounts'],
        ] : null,
    ];
}

/* ---------- emails ---------- */
function booking_rows(array $b, bool $for_business = false): array
{
    $p = booking_public($b);
    $rows = [
        'Booking' => $b['ref'],
        'Service' => $b['service_name'] . ($b['package_name'] ? "\n" . $b['package_name'] . ($b['size_label'] ? ', ' . $b['size_label'] : '') : ''),
    ] + (is_web($b) ? [
        'First meeting' => has_day($b) ? $p['date'] . ' at ' . $p['time'] . ' Eastern Time' : $p['plan'],
        'How we meet' => meeting_way($b)[0],
        'Business address' => $p['address'],
    ] : (has_day($b) ? ['Date' => $p['date'], 'Time' => $p['time'] . ' Eastern Time'] : ['Dates' => $p['plan']]) + ['Address' => $p['address']]);
    $lines = [];
    foreach ($p['items'] as $i) $lines[] = $i['label'] . ': ' . $i['amount'];
    $rows['Price'] = implode("\n", $lines);
    $rows['Total'] = $p['total'] ?? 'To be confirmed';
    if (is_deposit($b)) $rows[is_web($b) ? 'First payment' : 'Deposit'] = money((int) $b['deposit_cents'], true) . ' (' . ($p['deposit_paid'] ? 'paid' : 'not paid yet') . (is_web($b) ? '' : ', not refundable') . ')';
    if ($for_business) {
        $rows['Customer'] = $b['name'] . ($b['company'] ? ', ' . $b['company'] : '');
        $rows['Email'] = $b['email'];
        $rows['Phone'] = $b['phone'];
        $rows['Payment'] = payment_label($b);
        if (is_web($b)) foreach (['Current website' => 'site', 'Website they like' => 'like'] as $label => $k) if (web_details($b)[$k] !== '') $rows[$label] = web_details($b)[$k];
        if ($b['details'] !== '') $rows['Details'] = $b['details'];
    }
    return $rows;
}

/* The rows that say what, when and where, for the shorter emails. */
function booking_rows_short(array $b, array $more = []): array
{
    return array_intersect_key(booking_rows($b), array_flip(['Booking', 'Service', 'Date', 'Time', 'Dates', 'Address', 'First meeting', 'How we meet', ...$more]));
}

function payment_label(array $b): string
{
    $terms = ['requested' => ', Net 30 asked for', 'approved' => ', Net 30'][$b['terms_status'] ?? ''] ?? '';
    return pay_way_label($b['payment_method']) . $terms . ', ' . strtolower(pay_state($b));
}

function booking_link(array $b): string
{
    return site_url('order.html?booking=' . $b['ref'] . '&t=' . $b['token']);
}

/* What a deposit means, in one sentence. */
function deposit_words(array $b, ?array $inv): string
{
    if (is_web($b)) return 'The rest' . ($inv ? ', ' . h(money(invoice_balance($inv), true)) . ',' : '') . ' is due before your website goes live.';
    return 'Your deposit isn\'t refundable. The rest' . ($inv ? ', ' . h(money(invoice_balance($inv), true)) . ',' : '') . ' is due before we deliver your finished media.';
}

/* "a, b and c" */
function word_list(array $words): string
{
    $words = array_values($words);
    return count($words) > 1 ? implode(', ', array_slice($words, 0, -1)) . ' and ' . end($words) : (string) ($words[0] ?? '');
}

/* Where to send a transfer, as rows for an email. */
function transfer_rows(array $t): array
{
    $rows = ['Amount to send' => money((int) $t['amount'], true), 'Payment reference' => $t['reference']];
    foreach ($t['accounts'] as $a) $rows[$a['title']] = implode("\n", array_map(fn($r) => $r[0] . ': ' . $r[1], $a['rows']));
    return $rows;
}

/* Which kind of order email this booking gets now: discuss (Pay Later – We Will Contact
   You), quote, net30, transfer, paid, deposit, processing, later (pay later), invoice (confirmed, paid by invoice) or unpaid (an
   invoice that confirms the booking once it's paid). */
function booking_state(array $b): string
{
    $pay = $b['payment_status'];
    if (to_discuss($b)) return 'discuss';
    if ($b['total_cents'] === null) return 'quote';
    if (($b['terms_status'] ?? '') === 'requested') return 'net30';
    $by_payment = ['paid' => 'paid', 'deposit_paid' => 'deposit', 'processing' => 'processing', 'awaiting_transfer' => 'transfer'][$pay] ?? '';
    if ($by_payment !== '') return $by_payment;
    if ($b['payment_method'] === 'paylater') return 'later';
    return $b['status'] === 'confirmed' ? 'invoice' : 'unpaid';
}

/* What the customer should know about the payment, for {payment} in the order emails. */
function booking_payment_words(array $b, ?array $inv, string $state): string
{
    $number = $inv ? h($inv['number']) : '';
    $held = has_day($b) ? ' Your time is held for you.' : '';
    switch ($state) {
        case 'discuss':
            return 'You chose to pay later, so there is nothing to pay today. We will contact you shortly to discuss the timeline for your project and the payment details.';
        case 'quote':
            return 'Part of the price needs our confirmation first, so we\'ll review your order and email you the final price with an invoice.'
                . ($b['payment_method'] === 'paylater' ? ' You\'ll have ' . paylater_days() . ' days to pay it.' : '')
                . ($b['pay_wish'] ? ' It has a secure link to pay by ' . (WISH_WAYS[$b['pay_wish']] ?? 'card') . '. Nothing is charged before that.' : '') . ($b['payment_method'] === 'paylater' ? '' : ' Payment is due when the invoice arrives.') . $held;
        case 'net30':
            return 'You asked to pay within 30 days (Net 30). We\'ll look at that and email you our answer with your invoice.' . $held;
        case 'paid':
            return 'Your payment went through' . ($inv ? ', and your paid invoice is attached.' : '.');
        case 'deposit':
            return 'Your ' . kind_word($b, 'deposit', 'first payment') . ' of ' . h(money((int) $inv['paid_cents'], true)) . ' went through. ' . deposit_words($b, $inv) . ' You can pay it any time with the button below.';
        case 'processing':
            return 'Your ' . ($b['payment_method'] === 'paypal' ? 'PayPal' : 'bank') . ' payment of ' . h(money(booking_due_now($b), true)) . ' is on its way. '
                . ($b['payment_method'] === 'paypal' ? 'PayPal is still checking it.' : 'Banks take up to 4 business days.') . ' We\'ll email your receipt when it arrives.' . (is_deposit($b) ? ' ' . deposit_words($b, null) : '');
        case 'transfer':
            $t = transfer_of($b);
            return 'Send ' . h(money((int) ($t['amount'] ?? 0), true)) . ' by bank or wire transfer to the account below' . ($b['pay_by'] ? ' by ' . h(short_day($b['pay_by'])) : '')
                . ', with the reference, so we can match it. Your booking is confirmed when the money arrives.' . (is_deposit($b) ? ' ' . deposit_words($b, null) : '');
        case 'later':
            return 'With Book now, pay later there is nothing to pay today. ' . ($inv ? 'Your invoice ' . $number . ' is attached. ' . due_words($inv, $b) : 'We\'ll email your invoice shortly.') . ' ' . implode(' ', how_to_pay($b));
        case 'invoice':
            return (($b['terms'] ?? '') === 'net30' ? 'We approved your request to pay within 30 days (Net 30). ' : '') . ($inv ? 'Your invoice ' . $number . ' is attached. ' . due_words($inv, $b) : 'We\'ll email your invoice shortly.') . ' ' . implode(' ', how_to_pay($b));
    }
    return ($inv ? 'Your invoice ' . $number . ' is attached. ' . due_words($inv, $b) : 'We\'ll email your invoice shortly.') . (has_day($b) ? ' Your time is held, and your booking' : ' Your booking') . ' is confirmed when ' . (is_web($b) && is_deposit($b) ? 'the first payment arrives. ' : 'it\'s paid. ') . implode(' ', how_to_pay($b));
}

/* The customer's order email: "we received it" while it isn't confirmed, "you're booked"
   once it is. With an invoice, it carries it as a PDF.

   The confirmation has everything in one email: the invoice, the signed agreement, the
   coupon for the next order, and the documents set for this email on the Documents page,
   like the Client Guide of the service. Only what is really there is attached and named:
   an agreement that isn't signed by both yet follows by itself (send_signed_agreement),
   and what is missing is written on the order. */
function send_booking_email(array $b, ?array $inv, string $note = ''): bool|string
{
    if ($b['status'] === 'cancelled') return 'Not sent: the booking was cancelled.';
    $id = (int) $b['id'];
    $state = booking_state($b);
    $owed = $inv && invoice_balance($inv) > 0;
    $rows = ($note !== '' ? ['Note' => $note] : []) + booking_rows($b);
    if ($state === 'transfer' && ($t = transfer_of($b))) $rows = transfer_rows($t) + $rows;
    if ($inv) $rows['Invoice'] = $inv['number'] . ($owed ? ($state === 'deposit' ? ', ' . money(invoice_balance($inv), true) . ' still to pay' : (is_web($b) && is_deposit($b) ? ', ' . money(owed_now($b, $inv), true) . ' due now' : ', due ' . due_day($inv))) : ', paid');
    $words = booking_payment_words($b, $inv, $state);
    $agreed = agreement_of($b);
    $confirmed = $b['status'] === 'confirmed';
    $copy = $confirmed ? agreement_signed_copy($b) : null;
    $title = agreement_kind($b)['name'];
    $later = $confirmed ? 'We\'ll email you the signed copy.' : 'Once your booking is confirmed, we email you the signed copy.';
    $sign = ['client_signed' => 'You signed the ' . $title . '. ' . $later, 'signed' => $copy ? 'Your signed ' . $title . ' is attached. Please keep it.' : 'Your ' . $title . ' is signed by both of us. ' . $later,
        'sent' => 'Please sign your ' . $title . ' with the button below: we can\'t start work without it.'][$agreed['status'] ?? ''] ?? '';
    if (!$agreed && $state === 'quote') $sign = 'With the final price you also get a link to read and sign the ' . $title . '.';
    $guide = '';
    $missing = [];
    if ($confirmed) {
        // the documents for this service, by name, as far as their files are there
        $docs = array_column(array_filter(documents_attached('booking_confirmation', $b), fn($d) => document_file((int) $d['id']) !== null), 'title');
        if ($docs) $guide = 'Also attached: ' . word_list($docs) . '. Please read ' . (count($docs) > 1 ? 'them' : 'it') . ' before ' . kind_word($b, 'your shoot', 'we meet') . '.';
        $rows += coupon_row('booking_confirmation', $b);
        $in = array_filter([$inv ? 'Invoice ' . $inv['number'] : '', $copy ? 'Signed ' . $title : '', ...$docs]);
        if ($in) $rows['Attached'] = implode("\n", $in);
        if (!$inv && !to_discuss($b) && $state !== 'processing') $missing[] = 'the invoice';
        if (!$copy) $missing[] = 'the signed agreement';
        if (!is_web($b) && !documents_for_service('booking_confirmation', $b)) $missing[] = 'a Client Guide for this service';
    }
    $ok = send_template($confirmed ? 'booking_confirmation' : 'order_confirmation', [
        'booking' => $b,
        'to' => $inv ? bill_to($b) : $b['email'],
        'vars' => ['payment' => ['html' => $words], 'agreement' => $sign, 'guide' => $guide, 'coupon' => $confirmed ? ['html' => coupon_html()] : ''] + booking_vars($b, $inv),
        'rows' => $rows,
        'button' => [$state === 'deposit' ? (is_web($b) ? 'View your booking' : 'Pay the rest') : ($owed ? 'View and pay invoice' : 'View your booking'), booking_link($b)],
        // a transfer order gets two emails: where to send the money, then the confirmation
        'key' => 'customer:' . (in_array($state, ['transfer', 'net30', 'quote', 'unpaid'], true) ? $state : 'confirmation') . ':' . $id,
        'type' => 'confirmation',
        'files' => ($inv ? ['invoice' => (int) $inv['id']] : []) + ($copy ? ['agreement' => (int) $copy['id']] : []),
    ]);
    if ($ok && $missing) log_event($id, 'attention', 'The confirmation email went out without ' . word_list($missing) . '.');
    if ($ok && $inv && $owed && !$inv['sent_at']) update('invoices', (int) $inv['id'], ['sent_at' => now_utc()]);
    log_event($id, $ok ? 'email' : 'email_failed', ($ok ? ($b['status'] === 'confirmed' ? 'Confirmation' : 'Order email') . ($inv ? ' and invoice ' . $inv['number'] : '') . ' emailed to ' : 'Could not email the confirmation to ') . $b['email'] . '.');
    return $ok;
}

/* The same confirmation for an order the owner confirms, by hand or with its invoice. Null
   when the customer has it already, or it's switched off: then the usual email goes out. */
function send_confirmation_now(array $b, ?array $inv, string $note = ''): ?bool
{
    $run = run_find('booking_confirmation', 'booking:' . $b['id']);
    if ($b['status'] !== 'confirmed' || !auto_on('booking_confirmation') || $run && $run['status'] !== 'failed') return null;
    return auto_now('booking_confirmation', 'booking:' . $b['id'], ['booking' => $b, 'invoice' => $inv ? (int) $inv['id'] : null], fn() => send_booking_email($b, $inv, $note));
}

/* An order was placed, or its first payment confirmed it: the customer's email, the
   business's alert, and everything planned for it. Returns the customer email's id in the
   email log, or 0 when none was sent. */
function notify_booking(array $b, ?array $inv = null): int
{
    $id = (int) $b['id'];
    if (empty($b['contact_id'])) $b = contact_for_booking($b);
    convert_inquiries($b);
    mail_last_id(0);
    $sent = auto_now($b['status'] === 'confirmed' ? 'booking_confirmation' : 'order_received', 'booking:' . $id, ['booking' => $b, 'invoice' => $inv ? (int) $inv['id'] : null], fn() => send_booking_email($b, $inv));
    $mail = $sent ? mail_last_id() : 0;

    // the business's alert
    $state = booking_state($b);
    $owed = $inv && invoice_balance($inv) > 0;
    $way = pay_way_label($b['payment_method']);
    // the invoice went with the customer's email, so only say it arrived when that email did
    $number = $inv ? 'Invoice ' . h($inv['number']) : '';
    $mailed = $sent ? ' was emailed to them' : ' is made, but the email to them didn\'t send';
    $first = is_web($b) && is_deposit($b);
    $how = ['discuss' => 'pay later, awaiting payment discussion', 'quote' => 'price to confirm', 'net30' => 'asks for Net 30', 'paid' => 'paid', 'deposit' => $first ? 'first payment made' : 'deposit paid', 'processing' => 'bank payment on its way',
        'transfer' => 'waiting for a transfer', 'invoice' => $sent ? 'invoice sent' : 'invoice made', 'later' => 'book now, pay later', 'unpaid' => 'waiting for the payment'][$state];
    $say = [
        'discuss' => 'They chose "Pay Later – We Will Contact You", so nothing was paid. Contact them at ' . h($b['phone']) . ' or ' . h($b['email']) . ' to discuss the project timeline and the payment, then make the invoice on the order.',
        'quote' => 'Part of the price needs confirming: set it on the order, then send the invoice.' . ($b['payment_method'] === 'paylater' ? ' They chose Book now, pay later.' : '')
            . ($b['pay_wish'] ? ' They would like to pay by ' . (WISH_WAYS[$b['pay_wish']] ?? 'card') . '.' : ''),
        'net30' => 'They asked to pay within 30 days. Approve or decline that on the order; the invoice then goes out by itself.',
        'paid' => 'They paid in full (' . h($way) . ').',
        'deposit' => 'They ' . kind_word($b, 'paid the deposit', 'made the first payment') . ' (' . h($way) . '). ' . ($inv ? h(money(invoice_balance($inv), true)) . ' is due before ' . kind_word($b, 'you deliver the media', 'the website goes live') . '.' : ''),
        'processing' => 'They paid from their bank account. It can take up to 4 business days to arrive, so don\'t ' . kind_word($b, 'deliver the media', 'start the work') . ' until it\'s marked paid.',
        'transfer' => 'They\'ll send a bank or wire transfer.' . (has_day($b) ? ' The time is held until it arrives.' : ''),
        'invoice' => 'They pay by invoice.' . ($inv ? ' ' . $number . $mailed . '.' : ''),
        'later' => 'They chose Book now, pay later' . ($inv ? '. ' . $number . $mailed . '. It\'s due by ' . h(short_day($inv['due_on'])) . '.' : '.') . ' The booking is confirmed.',
        'unpaid' => 'The ' . ($first ? 'first payment of ' . h(money((int) $b['deposit_cents'], true)) : 'payment') . ' is due now, and confirms the booking. A check or another payment outside the website is recorded on the order.' . ($inv ? ' ' . $number . $mailed . '.' : ''),
    ][$state];
    $istate = $inv ? invoice_state($inv) : '';
    $extra = $inv ? ['Invoice' => $inv['number'] . ', ' . ($owed && $istate === 'open' ? (rest_open($inv) ? money(invoice_balance($inv), true) . ' due before ' . kind_word($b, 'delivery', 'launch') : ($first ? money(owed_now($b, $inv), true) . ' due now' : 'due ' . short_day($inv['due_on'])))
        : strtolower(invoice_state_label($inv)) . ($owed ? ', was due ' . short_day($inv['due_on']) : ''))] : [];
    notify_booking_alert('booking_new', 'booking_new:' . $id, $b, 'New order, ' . $how . ': ' . $b['service_name'] . (has_day($b) ? ', ' . short_day($b['day']) : '') . ' (' . $b['ref'] . ')', 'New order from ' . $b['name'],
        [h($b['name']) . ' booked ' . h($b['service_name']) . (has_day($b) ? (is_web($b) ? ', with the first meeting on ' : ' for ') . h(nice_date($b['day'])) . ' at ' . h(nice_time($b['start_time'])) . '. '
            : '. ' . kind_word($b, 'There is no date yet: plan the dates', 'The first meeting has no date yet: plan it') . ' with them, then add it on the order. ') . $say], $extra);
    crm_sync($id);
    return $mail;
}

/* Is a payment that didn't go through still the last word on this booking? */
function payment_still_failed(?array $b): bool
{
    return $b && $b['status'] !== 'cancelled' && in_array($b['payment_status'], ['failed', 'overdue'], true) && booking_due_now($b) > 0;
}

/* A payment didn't go through: the customer hears why and gets a secure link to pay again. */
function send_payment_failed_email(array $b, string $why = ''): bool|string
{
    if (!payment_still_failed($b)) return 'Not sent: the payment was sorted out, or the booking was cancelled.';
    $bank = in_array($b['payment_method'], ['ach', 'transfer'], true) && ($b['status'] === 'confirmed' || bank_checked($b));
    $held = $b['status'] === 'pending' && $b['hold_until'] ? (new DateTimeImmutable($b['hold_until'], new DateTimeZone('UTC')))->setTimezone(business_tz()) : null;
    $words = 'Please pay again with the button below, ' . ($bank ? 'from the same account, another account or a card.' : 'with the same card, another card or another way to pay.')
        . ($held && $held > now_local() && has_day($b) ? ' We\'re holding your time until ' . $held->format($held->format('Y-m-d') === now_local()->format('Y-m-d') ? 'g:i A' : 'F j, g:i A') . ' Eastern Time.' : '');
    $due = money(booking_due_now($b), true);
    // Stripe's reason is written for the customer when it speaks to them ("Your card was declined.")
    $rows = ['Amount due' => $due] + ($why !== '' && !preg_match('/customer/i', $why) ? ['Reason' => $why] : []) + booking_rows($b);
    $ok = send_template('payment_failed', ['booking' => $b, 'vars' => ['amount' => $due, 'payment' => $words] + booking_vars($b), 'rows' => $rows, 'button' => ['Pay now', booking_link($b)]]);
    log_event((int) $b['id'], $ok ? 'email' : 'email_failed', ($ok ? 'Emailed the customer a link to pay again: ' : 'Could not email the customer about the failed payment: ') . $b['email'] . '.');
    return $ok;
}

/* The customer's receipt for a payment (in full or in part). The business's alert is
   notify_payment(). */
function send_receipt_email(array $b, ?array $inv, array $p): bool
{
    $full = !$inv || $inv['status'] === 'paid';
    $amount = money((int) $p['amount_cents'], true);
    $words = $inv ? ($full ? 'Your invoice is paid in full; a copy is attached.' : (is_deposit($b) ? deposit_words($b, $inv) : 'The rest, ' . h(money(invoice_balance($inv), true)) . ', is ' . (due_at_booking($inv) ? 'due now.' : 'due by ' . h(short_day($inv['due_on'])) . '.'))) : '';
    $ok = send_template('payment_confirmation', [
        'booking' => $b,
        'vars' => ['amount' => $amount, 'payment' => ['html' => $words]] + booking_vars($b, $inv),
        'rows' => ($inv ? invoice_rows($inv, $b) : []) + ['Payment' => $amount . ', ' . $p['method']] + booking_rows($b),
        'button' => $full ? null : ['View and pay invoice', booking_link($b)],
        'key' => 'customer:receipt:' . (int) $p['id'],
        'type' => 'receipt',
        'files' => $inv ? ['invoice' => (int) $inv['id']] : [],
    ]);
    log_event((int) $b['id'], $ok ? 'email' : 'email_failed', ($ok ? 'Payment receipt emailed to ' : 'Could not email the receipt to ') . $b['email'] . '.');
    return $ok;
}

/* Emails the customer about a change made in the admin. */
function send_status_email(array $b, string $kind, string $note = ''): bool
{
    $names = ['confirmed' => 'status_confirmed', 'rescheduled' => 'status_rescheduled', 'scheduled' => 'status_scheduled', 'cancelled' => 'status_cancelled', 'completed' => 'completed'];
    if (!isset($names[$kind])) return false;
    if ($kind === 'confirmed' && ($sent = send_confirmation_now($b, current_invoice($b), $note)) !== null) return $sent;
    // one email for each change, however often the button is pressed
    $event = 'status:' . (int) $b['id'] . ':' . $kind . ':' . $b['day'] . 'T' . $b['start_time'] . ':' . gmdate('YmdHi');
    return auto_now('status_update', $event, ['booking' => $b, 'trigger' => 'You changed the order: ' . $kind], function () use ($b, $kind, $note, $names) {
        $inv = current_invoice($b);
        $owed = $inv && invoice_balance($inv) > 0;
        $button = $kind === 'cancelled' ? null : ($owed ? ['View and pay invoice', booking_link($b)] : ($kind === 'completed' ? null : ['View your booking', booking_link($b)]));
        $ok = send_template($names[$kind], ['booking' => $b, 'vars' => ['note' => $note] + booking_vars($b, $inv), 'rows' => $kind === 'completed' ? [] : booking_rows($b), 'button' => $button, 'type' => 'status_' . $kind]);
        log_event((int) $b['id'], $ok ? 'email' : 'email_failed', ($ok ? 'Emailed the customer: ' : 'Could not email the customer: ') . lcfirst(EMAIL_TEMPLATES[$names[$kind]][0]) . '.');
        return $ok;
    });
}

/* ---------- delivery ---------- */
/* The finished media goes to the customer: saves the download link, completes the order
   and emails the link. */
function deliver_booking(array $b, string $url, string $note, string $by, bool $anyway = false): bool
{
    $id = (int) $b['id'];
    if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https://#i', $url) || strlen($url) > 500) throw new InvalidArgumentException('Enter the full ' . kind_word($b, 'download link', 'website address') . ', starting with https://');
    if (!in_array($b['status'], ['confirmed', 'completed'], true)) throw new InvalidArgumentException('Only a confirmed booking can be delivered.');
    $block = delivery_block($b);
    if ($block && !$anyway) throw new InvalidArgumentException($block . ' Tick "' . kind_word($b, 'Deliver anyway', 'Go live anyway') . '" if you want to send it now.');
    update('bookings', $id, ['delivery_url' => $url, 'delivered_at' => now_utc(), 'status' => 'completed', 'updated_at' => now_utc()]);
    log_event($id, 'delivered', $by . kind_word($b, ' delivered the media', ' put the website live') . ($block ? ', although: ' . lcfirst($block) : '.'));
    $b = booking_by_id($id);
    $sent = auto_now('delivery_email', 'delivery:' . $id . ':' . substr(hash('sha256', $url), 0, 16), ['booking' => $b], fn() => send_delivery_email($b, $note));
    crm_sync($id);
    return $sent;
}

function send_delivery_email(array $b, string $note = ''): bool|string
{
    if ((string) $b['delivery_url'] === '') return 'Not sent: the order has no ' . kind_word($b, 'download link', 'website address') . '.';
    $rows = is_web($b) ? array_intersect_key(booking_rows($b), array_flip(['Booking', 'Service'])) + ['Your website' => $b['delivery_url']] : array_intersect_key(booking_rows($b), array_flip(['Booking', 'Service', 'Date', 'Address']));
    $ok = send_template('delivery', ['booking' => $b, 'vars' => ['note' => $note] + booking_vars($b), 'rows' => $rows, 'button' => [kind_word($b, 'Download your media', 'Open your website'), $b['delivery_url']],
        'key' => 'customer:delivery:' . (int) $b['id'] . ':' . substr(hash('sha256', (string) $b['delivery_url']), 0, 16)]);
    log_event((int) $b['id'], $ok ? 'email' : 'email_failed', ($ok ? kind_word($b, 'Download link', 'Website address') . ' emailed to ' : 'Could not email the ' . kind_word($b, 'download link', 'website address') . ' to ') . $b['email'] . '.');
    return $ok;
}

function first_name(string $name): string
{
    return explode(' ', trim($name))[0] ?: $name;
}
