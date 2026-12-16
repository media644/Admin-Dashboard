<?php
/* Bookings: the catalog, prices, open times, creating a booking, payments and emails.
   Every price is worked out here on the server from the database; what the browser
   sends is only the customer's choices. */
defined('CDI') || exit;

require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/stripe.php';

const ACTIVE_STATUSES = ['pending', 'confirmed'];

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
function catalog(): array
{
    $services = rows('SELECT * FROM services WHERE active = 1 ORDER BY sort, id');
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
            'dark' => (bool) $p['dark'],
        ];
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
        ], $services),
        'categories' => $categories,
        'areas' => $areas,
        'payments' => [
            'card' => setting('allow_card') === '1' && stripe_on(),
            'invoice' => setting('allow_invoice') === '1' || !(setting('allow_card') === '1' && stripe_on()),
            'invoice_days' => (int) setting('invoice_days', '7'),
            'test_mode' => stripe_on() && stripe_test_mode(),
        ],
        'agreement' => setting('agreement_url'),
        'hours' => hours_list(),
        'area_text' => setting('area_text'),
    ];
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

/* Bookings that take up time on $day, as [start, end] minutes with the travel buffer. */
function busy_on(string $day, ?int $ignore_id = null): array
{
    $buffer = (int) setting('buffer_minutes', '30');
    $now = now_utc();
    $list = rows(
        "SELECT id, start_time, duration_minutes FROM bookings
          WHERE day = ? AND status IN ('pending', 'confirmed')
            AND (payment_method <> 'card' OR payment_status = 'paid' OR status = 'confirmed' OR hold_until > ?)",
        [$day, $now]
    );
    $out = [];
    foreach ($list as $b) {
        if ($ignore_id && (int) $b['id'] === $ignore_id) continue;
        $s = minutes($b['start_time']);
        $out[] = [$s - $buffer, $s + (int) $b['duration_minutes'] + $buffer];
    }
    return $out;
}

/* Start times still open on $day for a shoot of $duration minutes. */
function open_times(string $day, int $duration, ?int $ignore_id = null): array
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, business_tz());
    if (!$date || $date->format('Y-m-d') !== $day) return [];
    if (row('SELECT id FROM blocked_dates WHERE day = ?', [$day])) return [];
    $h = hours()[(int) $date->format('w')];
    if (!$h) return [];

    $now = now_local();
    $earliest = $now->modify('+' . max(0, (int) setting('lead_hours', '24')) . ' hours');
    $latest = $now->setTime(23, 59)->modify('+' . max(1, (int) setting('window_days', '90')) . ' days');
    if ($date > $latest) return [];

    $step = max(15, (int) setting('slot_minutes', '30'));
    $open = minutes($h[0]);
    $close = minutes($h[1]);
    $busy = busy_on($day, $ignore_id);
    $times = [];
    for ($t = $open; $t + $duration <= $close; $t += $step) {
        $start = $date->setTime(intdiv($t, 60), $t % 60);
        if ($start < $earliest) continue;
        foreach ($busy as [$bs, $be]) {
            if ($t < $be && $t + $duration > $bs) continue 2;
        }
        $times[] = hm($t);
    }
    return $times;
}

/* Open times for every day of a month ("YYYY-MM"). */
function open_month(string $month, int $duration): array
{
    $first = DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01', business_tz());
    if (!$first) return [];
    $out = [];
    $days = (int) $first->format('t');
    for ($i = 0; $i < $days; $i++) {
        $day = $first->modify("+$i days")->format('Y-m-d');
        $t = open_times($day, $duration);
        if ($t) $out[$day] = $t;
    }
    return $out;
}

/* Runs $fn while no other request can create a booking, so two people can't take
   the same time. */
function with_booking_lock(callable $fn)
{
    $pdo = db();
    if (db_driver() === 'mysql') {
        $got = (int) $pdo->query("SELECT GET_LOCK('cdi_booking', 10)")->fetchColumn();
        if ($got !== 1) throw new RuntimeException('Busy, try again');
        try { return $fn(); }
        finally { $pdo->query("SELECT RELEASE_LOCK('cdi_booking')"); }
    }
    if (db_driver() === 'pgsql') {
        $pdo->beginTransaction();
        try {
            $pdo->query('SELECT pg_advisory_xact_lock(424242)'); // held until commit or rollback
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
    $sizeLabel = null;

    if ($hasPackages) {
        $package = row('SELECT * FROM packages WHERE id = ? AND active = 1', [(int) ($in['package'] ?? 0)]);
        if (!$package || !in_array((int) $package['category_id'], $catIds, true)) throw new InvalidArgumentException('Choose a package.');
        foreach ($cats as $c) if ((int) $c['id'] === (int) $package['category_id']) $category = $c;
        $sizes = lines_of($category['sizes'] ?? '');
        $size = null;
        if ($sizes) {
            $size = filter_var($in['size'] ?? null, FILTER_VALIDATE_INT);
            if ($size === false || $size === null || !isset($sizes[$size])) throw new InvalidArgumentException('Choose the property size.');
            $sizeLabel = $sizes[$size];
        }
        $tiers = tiers_of($package['tiers']);
        $cents = $tiers !== null && $size !== null ? ($tiers[$size] ?? null) : ($package['price_cents'] === null ? null : (int) $package['price_cents']);
        if ($cents === null) $unknown = true;
        $items[] = ['label' => $package['full_name'] . ($sizeLabel ? ', ' . $sizeLabel : ''), 'cents' => $cents, 'kind' => 'package'];

        $want = array_unique(array_map('intval', (array) ($in['addons'] ?? [])));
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
    } else {
        $unknown = true;
        $items[] = ['label' => $service['name'], 'cents' => null, 'kind' => 'service'];
    }

    // Travel: a ZIP code listed on an area decides it; otherwise the area the customer chose.
    $zip = preg_replace('/[^0-9]/', '', (string) ($in['zip'] ?? ''));
    $area = null;
    if ($zip !== '') {
        foreach (rows('SELECT * FROM areas WHERE active = 1 ORDER BY sort, id') as $a) {
            if (in_array($zip, preg_split('/[^0-9]+/', (string) $a['zips']), true)) { $area = $a; break; }
        }
    }
    $areaChoice = (string) ($in['area'] ?? '');
    if (!$area && ctype_digit($areaChoice)) $area = row('SELECT * FROM areas WHERE id = ? AND active = 1', [(int) $areaChoice]);
    if (!$area && $areaChoice !== 'other') throw new InvalidArgumentException('Choose where the shoot is.');
    $travel = $area ? ($area['fee_cents'] === null ? null : (int) $area['fee_cents']) : null;
    if ($travel === null) $unknown = true;

    $subtotal = 0;
    foreach ($items as $it) $subtotal += (int) $it['cents'];
    $duration = (int) ($package['duration_minutes'] ?? 0) ?: (int) $service['duration_minutes'];

    return [
        'service' => $service,
        'package' => $package,
        'size_label' => $sizeLabel,
        'items' => $items,
        'area' => $area,
        'area_name' => $area['name'] ?? 'Outside our listed areas',
        'subtotal' => $subtotal,
        'travel' => $travel,
        'total' => $unknown ? null : $subtotal + (int) $travel,
        'duration' => max(30, $duration),
    ];
}

/* ---------- creating a booking ---------- */
function create_booking(array $in): array
{
    $priced = price_choices($in);

    $day = (string) ($in['date'] ?? '');
    $time = (string) ($in['time'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || !preg_match('/^\d{2}:\d{2}$/', $time)) throw new InvalidArgumentException('Choose a date and time.');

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
    if ($street === '' || $city === '' || $state === '') throw new InvalidArgumentException('Enter the shoot address.');
    if (!preg_match('/^\d{5}(-\d{4})?$/', $zip)) throw new InvalidArgumentException('Enter a 5 digit ZIP code.');
    if (empty($in['agree'])) throw new InvalidArgumentException('Please agree to the Media Services Agreement.');

    $cat = catalog()['payments'];
    $method = (string) ($in['payment'] ?? '');
    if ($method === 'card' && (!$cat['card'] || $priced['total'] === null || $priced['total'] <= 0)) $method = '';
    if ($method === 'invoice' && !$cat['invoice'] && $priced['total'] !== null) $method = '';
    if ($priced['total'] === null) $method = 'invoice'; // price is confirmed first, then invoiced
    if ($method === '') throw new InvalidArgumentException('Choose how you would like to pay.');

    $now = now_utc();
    $data = [
        'ref' => 'CDI-' . random_code(6),
        'token' => bin2hex(random_bytes(16)),
        'service_id' => (int) $priced['service']['id'],
        'service_name' => $priced['service']['name'],
        'package_id' => $priced['package'] ? (int) $priced['package']['id'] : null,
        'package_name' => $priced['package']['full_name'] ?? null,
        'size_label' => $priced['size_label'],
        'items' => json_encode($priced['items'], JSON_UNESCAPED_UNICODE),
        'day' => $day,
        'start_time' => $time,
        'duration_minutes' => $priced['duration'],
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
        'total_cents' => $priced['total'],
        'payment_method' => $method,
        'payment_status' => 'unpaid',
        'status' => $method === 'card' || $priced['total'] === null ? 'pending' : 'confirmed',
        'hold_until' => $method === 'card' ? gmdate('Y-m-d H:i:s', time() + 40 * 60) : null,
        'created_at' => $now,
        'updated_at' => $now,
    ];

    $id = with_booking_lock(function () use ($data, $day, $time, $priced) {
        if (!in_array($time, open_times($day, $priced['duration']), true)) {
            throw new InvalidArgumentException('That time was just taken or is no longer open. Please pick another time.');
        }
        for ($i = 0; $i < 5; $i++) {
            if (!row('SELECT id FROM bookings WHERE ref = ?', [$data['ref']])) break;
            $data['ref'] = 'CDI-' . random_code(6);
        }
        return insert('bookings', $data);
    });

    $b = booking_by_id($id);
    log_event($id, 'created', 'Booked online, ' . ($method === 'card' ? 'paying by card' : ($b['total_cents'] === null ? 'price to confirm' : 'paying by invoice')) . '.');
    return $b;
}

function booking_by_id(int $id): ?array { return row('SELECT * FROM bookings WHERE id = ?', [$id]); }

function booking_by_ref(string $ref, string $token): ?array
{
    $b = row('SELECT * FROM bookings WHERE ref = ?', [strtoupper($ref)]);
    return $b && hash_equals($b['token'], $token) ? $b : null;
}

/* After a booking is saved: card bookings go to Stripe Checkout; invoice bookings get
   their invoice and the emails. Returns where to send the customer next. */
function after_booking(array $b): array
{
    if ($b['payment_method'] === 'card') {
        $session = stripe_checkout_for($b);
        update('bookings', (int) $b['id'], ['stripe_session_id' => $session['id'], 'updated_at' => now_utc()]);
        return ['redirect' => $session['url']];
    }
    if ($b['total_cents'] !== null && stripe_on()) {
        try {
            $b = issue_invoice($b);
        } catch (Throwable $e) {
            log_event((int) $b['id'], 'invoice_failed', $e->getMessage());
        }
    }
    notify_booking($b);
    return ['redirect' => null];
}

function issue_invoice(array $b): array
{
    $inv = stripe_invoice_for($b);
    update('bookings', (int) $b['id'], [
        'stripe_invoice_id' => $inv['id'],
        'invoice_url' => $inv['hosted_invoice_url'] ?? null,
        'invoice_pdf' => $inv['invoice_pdf'] ?? null,
        'payment_status' => ($inv['status'] ?? '') === 'paid' ? 'paid' : 'invoice_sent',
        'payment_method' => 'invoice',
        'updated_at' => now_utc(),
    ]);
    log_event((int) $b['id'], 'invoice_sent', 'Stripe invoice ' . ($inv['number'] ?? $inv['id']) . ' sent to ' . $b['email'] . '.');
    return booking_by_id((int) $b['id']);
}

/* Marks a booking paid once, then confirms it and sends the emails. */
function mark_paid(array $b, string $how): array
{
    if ($b['payment_status'] === 'paid') return $b;
    $status = in_array($b['status'], ['pending', 'confirmed'], true) ? 'confirmed' : $b['status'];
    update('bookings', (int) $b['id'], ['payment_status' => 'paid', 'paid_at' => now_utc(), 'status' => $status, 'hold_until' => null, 'updated_at' => now_utc()]);
    log_event((int) $b['id'], 'paid', 'Paid ' . money($b['total_cents'] === null ? null : (int) $b['total_cents'], true) . ' (' . $how . ').');
    $b = booking_by_id((int) $b['id']);
    if ($b['status'] === 'cancelled') {
        // Paid after the time was released: the business sorts it out with the customer.
        log_event((int) $b['id'], 'attention', 'Payment arrived for a cancelled booking. Contact the customer.');
        return $b;
    }
    if ($b['payment_method'] === 'card') notify_booking($b);
    else send_paid_receipt($b);
    return $b;
}

/* For a card booking coming back from Stripe Checkout: asks Stripe whether it was paid. */
function check_checkout(array $b, string $session_id): array
{
    if ($b['payment_status'] === 'paid' || $session_id === '' || $session_id !== $b['stripe_session_id']) return $b;
    try {
        $s = stripe('GET', 'checkout/sessions/' . rawurlencode($session_id));
        if (($s['payment_status'] ?? '') === 'paid' && ($s['client_reference_id'] ?? '') === $b['ref']) {
            return mark_paid($b, 'card, Stripe Checkout');
        }
    } catch (Throwable $e) {
        error_log('Checkout check failed: ' . $e->getMessage());
    }
    return $b;
}

/* ---------- what the customer sees ---------- */
function booking_public(array $b): array
{
    $items = json_decode((string) $b['items'], true) ?: [];
    if ($b['travel_fee_cents'] !== null && (int) $b['travel_fee_cents'] > 0) $items[] = ['label' => 'Travel fee, ' . $b['area_name'], 'cents' => (int) $b['travel_fee_cents']];
    elseif ($b['travel_fee_cents'] === null) $items[] = ['label' => 'Travel fee, ' . $b['area_name'], 'cents' => null];
    $address = trim($b['street'] . ($b['unit'] ? ', ' . $b['unit'] : '') . ', ' . $b['city'] . ', ' . $b['state'] . ' ' . $b['zip'], ', ');
    return [
        'ref' => $b['ref'],
        'status' => $b['status'],
        'payment_status' => $b['payment_status'],
        'payment_method' => $b['payment_method'],
        'service' => $b['service_name'],
        'package' => $b['package_name'],
        'size' => $b['size_label'],
        'date' => nice_date($b['day']),
        'time' => nice_time($b['start_time']),
        'address' => $address,
        'name' => $b['name'],
        'email' => $b['email'],
        'items' => array_map(fn($i) => ['label' => $i['label'], 'amount' => $i['cents'] === null ? 'To be confirmed' : money((int) $i['cents'])], $items),
        'total' => $b['total_cents'] === null ? null : money((int) $b['total_cents']),
        'invoice_url' => $b['invoice_url'],
        // an unpaid card booking can be paid again by card, or switched to an invoice
        'can_pay' => $b['payment_method'] === 'card' && $b['payment_status'] !== 'paid' && $b['status'] === 'pending',
        'pay_card' => setting('allow_card') === '1' && stripe_on(),
        'pay_invoice' => setting('allow_invoice') === '1' || !(setting('allow_card') === '1' && stripe_on()),
    ];
}

/* ---------- emails ---------- */
function booking_rows(array $b, bool $for_business = false): array
{
    $p = booking_public($b);
    $rows = [
        'Booking' => $b['ref'],
        'Service' => $b['service_name'] . ($b['package_name'] ? "\n" . $b['package_name'] . ($b['size_label'] ? ', ' . $b['size_label'] : '') : ''),
        'Date' => $p['date'],
        'Time' => $p['time'] . ' Eastern Time',
        'Address' => $p['address'],
    ];
    $lines = [];
    foreach ($p['items'] as $i) $lines[] = $i['label'] . ': ' . $i['amount'];
    $rows['Price'] = implode("\n", $lines);
    $rows['Total'] = $p['total'] ?? 'To be confirmed';
    if ($for_business) {
        $rows['Customer'] = $b['name'] . ($b['company'] ? ', ' . $b['company'] : '');
        $rows['Email'] = $b['email'];
        $rows['Phone'] = $b['phone'];
        $rows['Payment'] = payment_label($b);
        if ($b['details'] !== '') $rows['Details'] = $b['details'];
    }
    return $rows;
}

function payment_label(array $b): string
{
    $paid = ['paid' => 'Paid', 'invoice_sent' => 'Invoice sent', 'unpaid' => 'Not paid yet', 'refunded' => 'Refunded', 'failed' => 'Payment failed'][$b['payment_status']] ?? $b['payment_status'];
    return ($b['payment_method'] === 'card' ? 'Card online' : 'Invoice') . ', ' . strtolower($paid);
}

function booking_link(array $b): string
{
    return site_url('order.html?booking=' . $b['ref'] . '&t=' . $b['token']);
}

/* The customer's confirmation and the business's notice. */
function notify_booking(array $b): void
{
    $quote = $b['total_cents'] === null;
    if ($quote) {
        $title = 'We received your booking request';
        $intro = ['Hi ' . h(first_name($b['name'])) . ', thanks for booking with us. Part of the price needs our confirmation first, so we\'ll review your request and email you the final price and an invoice. Your time is held for you.'];
    } elseif ($b['payment_status'] === 'paid') {
        $title = 'Your shoot is booked';
        $intro = ['Hi ' . h(first_name($b['name'])) . ', your payment went through and your shoot is confirmed. Here are the details.'];
    } else {
        $title = 'Your shoot is booked';
        $intro = ['Hi ' . h(first_name($b['name'])) . ', your shoot is confirmed. '
            . ($b['invoice_url'] ? 'Your invoice comes in a separate email from Stripe, and you can also pay it with the button below.' : 'We\'ll email your invoice shortly.')];
    }
    $after = ['Need to change something? Reply to this email or call ' . h(setting('phone')) . '.'];
    $button = $b['invoice_url'] && $b['payment_status'] !== 'paid' ? ['Pay invoice', $b['invoice_url']] : ['View your booking', booking_link($b)];
    $rows = booking_rows($b);
    $ok = send_mail($b['email'], $title . ' (' . $b['ref'] . ')', email_text($title, $intro, $rows, $button, $after), email_html($title, $intro, $rows, $button, $after), setting('email'));
    log_event((int) $b['id'], $ok ? 'email' : 'email_failed', ($ok ? 'Confirmation emailed to ' : 'Could not email confirmation to ') . $b['email'] . '.');

    $to = (string) setting('notify_email', setting('email'));
    $btitle = ($quote ? 'Booking request, price to confirm: ' : 'New booking: ') . $b['service_name'] . ', ' . nice_date($b['day']);
    $bintro = [$quote ? 'A customer booked online. Part of the price needs confirming: set it on the booking, then send the invoice.' : 'A customer booked online.'];
    $brows = booking_rows($b, true);
    $bbutton = ['Open in admin', app_url('admin/booking.php?id=' . $b['id'])];
    $ok = send_mail($to, $btitle, email_text($btitle, $bintro, $brows, $bbutton), email_html($btitle, $bintro, $brows, $bbutton), $b['email']);
    if (!$ok) log_event((int) $b['id'], 'email_failed', 'Could not email the booking notice to ' . $to . '.');
}

function send_paid_receipt(array $b): void
{
    $title = 'Payment received';
    $intro = ['Hi ' . h(first_name($b['name'])) . ', thanks, we received your payment for booking ' . h($b['ref']) . '.'];
    $rows = booking_rows($b);
    $ok = send_mail($b['email'], $title . ' (' . $b['ref'] . ')', email_text($title, $intro, $rows), email_html($title, $intro, $rows), setting('email'));
    log_event((int) $b['id'], $ok ? 'email' : 'email_failed', ($ok ? 'Payment receipt emailed to ' : 'Could not email the receipt to ') . $b['email'] . '.');
    send_mail((string) setting('notify_email', setting('email')), 'Paid: ' . $b['ref'] . ', ' . $b['name'], email_text('Booking paid', ['Booking ' . $b['ref'] . ' is now paid.'], booking_rows($b, true)), null, $b['email']);
}

/* Emails the customer about a change made in the admin. */
function send_status_email(array $b, string $kind, string $note = ''): bool
{
    $first = h(first_name($b['name']));
    $map = [
        'confirmed' => ['Your shoot is confirmed', "Hi $first, your shoot is confirmed. Here are the details."],
        'rescheduled' => ['Your shoot has a new time', "Hi $first, your shoot has been moved. Here are the new details."],
        'cancelled' => ['Your booking was cancelled', "Hi $first, your booking has been cancelled. If this is unexpected, reply to this email."],
        'completed' => ['Thanks for working with us', "Hi $first, thanks for choosing us. Your media is on its way or already delivered."],
    ];
    if (!isset($map[$kind])) return false;
    [$title, $intro] = $map[$kind];
    $paras = [$intro];
    if ($note !== '') $paras[] = nl2br(h($note));
    $button = $kind === 'cancelled' || $kind === 'completed' ? null : ($b['invoice_url'] && $b['payment_status'] !== 'paid' ? ['Pay invoice', $b['invoice_url']] : ['View your booking', booking_link($b)]);
    $rows = $kind === 'completed' ? [] : booking_rows($b);
    $ok = send_mail($b['email'], $title . ' (' . $b['ref'] . ')', email_text($title, $paras, $rows, $button), email_html($title, $paras, $rows, $button), setting('email'));
    log_event((int) $b['id'], $ok ? 'email' : 'email_failed', ($ok ? 'Emailed the customer: ' : 'Could not email the customer: ') . strtolower($title) . '.');
    return $ok;
}

function first_name(string $name): string
{
    return explode(' ', trim($name))[0] ?: $name;
}
