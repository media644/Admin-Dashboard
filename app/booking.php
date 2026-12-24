<?php
/* Bookings: the catalog, prices, open times, creating a booking, payments and emails.
   Every price is worked out here on the server from the database; what the browser
   sends is only the customer's choices. */
defined('CDI') || exit;
require_once __DIR__ . '/content.php';

require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/stripe.php';
require_once __DIR__ . '/invoices.php';
require_once __DIR__ . '/notify.php';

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
            // lets the booking page show Stripe's card fields (public by design)
            'publishable_key' => setting('allow_card') === '1' ? stripe_publishable_key() : '',
        ],
        'agreement' => agreement_link(),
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

/* After a booking is saved: card bookings get a Stripe payment (with $in_page, one the
   booking page pays with Stripe's card fields; otherwise a Stripe Checkout page); invoice
   bookings get their invoice and the emails. Returns where to send the customer next. */
function after_booking(array $b, bool $in_page = false): array
{
    if ($b['payment_method'] === 'card' && $in_page) {
        $intent = stripe_intent_for($b);
        update('bookings', (int) $b['id'], ['stripe_session_id' => $intent['id'], 'payment_status' => 'pending', 'updated_at' => now_utc()]);
        return ['redirect' => null, 'client_secret' => $intent['client_secret'], 'amount' => (int) $intent['amount']];
    }
    if ($b['payment_method'] === 'card') {
        $session = stripe_checkout_for($b);
        update('bookings', (int) $b['id'], ['stripe_session_id' => $session['id'], 'payment_status' => 'pending', 'updated_at' => now_utc()]);
        return ['redirect' => $session['url']];
    }
    $inv = null;
    if ($b['total_cents'] !== null && (int) $b['total_cents'] > 0) {
        try {
            $inv = create_invoice($b);
            $b = booking_by_id((int) $b['id']);
        } catch (Throwable $e) {
            log_event((int) $b['id'], 'invoice_failed', 'Could not make the invoice: ' . $e->getMessage());
        }
    }
    notify_booking($b, $inv);
    return ['redirect' => null];
}

/* Makes a new invoice for the booking and emails it. Used from the admin. */
function issue_invoice(array $b, string $by): array
{
    if ($b['payment_status'] === 'paid' && $b['total_cents'] !== null && ($inv = current_invoice($b)) && (int) $inv['total_cents'] === (int) $b['total_cents']) {
        throw new InvalidArgumentException('This booking is already paid.');
    }
    $inv = create_invoice($b, $by);
    $b = booking_by_id((int) $b['id']);
    if ($b['status'] === 'pending') {
        update('bookings', (int) $b['id'], ['status' => 'confirmed', 'hold_until' => null, 'updated_at' => now_utc()]);
        $b = booking_by_id((int) $b['id']);
    }
    $sent = $inv['status'] === 'paid' ? false : send_invoice_email($b, $inv, 'new');
    return [$b, $inv, $sent];
}

/* Records a payment. Once the booking is paid in full it's confirmed and the customer
   gets a receipt (or, for a card booking just made, the booking confirmation). $amount
   defaults to what is still owed. $reference (Stripe's payment id, a check number) makes
   sure one payment is never counted twice. */
function mark_paid(array $b, string $how, string $reference = '', ?int $amount = null, bool $email = true, string $by = ''): array
{
    $id = (int) $b['id'];
    $was_waiting = $b['payment_method'] === 'card' && $b['status'] === 'pending';
    $inv = current_invoice($b);
    if (!$inv && $b['total_cents'] !== null && (int) $b['total_cents'] > 0) {
        $inv = create_invoice($b, $by ?: 'the website');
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

    if ($inv && $inv['status'] !== 'paid') {
        log_event($id, 'payment', 'Received ' . money($amount, true) . ' (' . $how . '). Still owed on ' . $inv['number'] . ': ' . money(invoice_balance($inv), true) . '.');
        if ($email) send_paid_receipt(booking_by_id($id), $inv, $p);
        notify_payment(booking_by_id($id), $inv, $p, $by);
        return booking_by_id($id);
    }

    $status = in_array($b['status'], ['pending', 'confirmed'], true) ? 'confirmed' : $b['status'];
    update('bookings', $id, ['payment_status' => 'paid', 'paid_at' => now_utc(), 'status' => $status, 'hold_until' => null, 'updated_at' => now_utc()]);
    log_event($id, 'paid', 'Paid ' . money($amount, true) . ' (' . $how . ')' . ($inv ? ', invoice ' . $inv['number'] . ' paid in full' : '') . '.');
    $b = booking_by_id($id);
    if ($b['status'] === 'cancelled') {
        // Paid after the time was released: the business sorts it out with the customer.
        log_event($id, 'attention', 'Payment arrived for a cancelled booking. Contact the customer.');
        notify_booking_alert('payment_problem', 'paid_cancelled:' . (int) $p['id'], $b, 'Payment for a cancelled booking: ' . money($amount, true) . ', ' . $b['ref'],
            'Money arrived for a cancelled booking', ['Booking ' . h($b['ref']) . ' was already cancelled when ' . h(money($amount, true)) . ' was paid. Contact the customer to rebook or refund.'],
            ['Amount' => money($amount, true) . ', ' . $p['method']]);
        return $b;
    }
    if ($was_waiting && $email) {
        // a card booking just paid: the confirmation, and the business's new booking alert
        notify_booking($b, $inv);
        return $b;
    }
    if ($email) send_paid_receipt($b, $inv, $p);
    notify_payment($b, $inv, $p, $by);
    return $b;
}

/* After paying (with the card fields on the booking page, pi_..., or on Stripe
   Checkout, cs_...): asks Stripe whether it was paid. */
function check_checkout(array $b, string $session_id): array
{
    if ($session_id === '' || $session_id !== $b['stripe_session_id']) return $b;
    if ($b['payment_status'] === 'paid') return $b;
    try {
        if (str_starts_with($session_id, 'pi_')) {
            $pi = stripe('GET', 'payment_intents/' . rawurlencode($session_id));
            if (($pi['status'] ?? '') === 'succeeded' && ($pi['metadata']['booking_ref'] ?? '') === $b['ref']) {
                return mark_paid($b, 'card, Stripe', (string) $pi['id'], isset($pi['amount_received']) ? (int) $pi['amount_received'] : null);
            }
            return $b;
        }
        $s = stripe('GET', 'checkout/sessions/' . rawurlencode($session_id));
        if (($s['payment_status'] ?? '') === 'paid' && ($s['client_reference_id'] ?? '') === $b['ref']) {
            return mark_paid($b, 'card, Stripe', (string) ($s['payment_intent'] ?? $s['id']), isset($s['amount_total']) ? (int) $s['amount_total'] : null);
        }
    } catch (Throwable $e) {
        error_log('Checkout check failed: ' . $e->getMessage());
    }
    return $b;
}

/* Card payments started on the booking page and never finished: once the time is no
   longer held, the payment is stopped and the booking cancelled (or recorded, if Stripe
   says it was paid after all). Runs once per request, a few bookings at a time. */
function release_stale_card_holds(): void
{
    static $done = false;
    if ($done || !stripe_on()) return;
    $done = true;
    $stale = rows("SELECT * FROM bookings WHERE status = 'pending' AND payment_method = 'card' AND payment_status <> 'paid'
                   AND hold_until IS NOT NULL AND hold_until < ? AND stripe_session_id LIKE 'pi_%' ORDER BY id LIMIT 5",
                  [gmdate('Y-m-d H:i:s', time() - 5 * 60)]);
    foreach ($stale as $b) {
        try {
            $pi = stripe('GET', 'payment_intents/' . rawurlencode($b['stripe_session_id']));
            if (($pi['status'] ?? '') === 'succeeded') {
                mark_paid($b, 'card, Stripe', (string) $pi['id'], isset($pi['amount_received']) ? (int) $pi['amount_received'] : null);
                continue;
            }
            if (($pi['status'] ?? '') === 'processing') continue;
            stripe_cancel_intent($b['stripe_session_id']);
        } catch (Throwable $e) {
            error_log('Stale card hold check failed for ' . $b['ref'] . ': ' . $e->getMessage());
            continue;
        }
        update('bookings', (int) $b['id'], ['status' => 'cancelled', 'payment_status' => 'unpaid', 'hold_until' => null, 'updated_at' => now_utc()]);
        log_event((int) $b['id'], 'released', 'Card payment wasn\'t finished in time, so the booking was cancelled and the time released.');
        notify_cancelled_unpaid($b, 'The customer started paying by card but didn\'t finish, so the booking was cancelled and its time released.');
    }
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
    if ($b['travel_fee_cents'] !== null && (int) $b['travel_fee_cents'] > 0) $items[] = ['label' => 'Travel fee, ' . $b['area_name'], 'cents' => (int) $b['travel_fee_cents']];
    elseif ($b['travel_fee_cents'] === null) $items[] = ['label' => 'Travel fee, ' . $b['area_name'], 'cents' => null];
    $inv = current_invoice($b);
    $live = $b['status'] !== 'cancelled';
    $card_ok = setting('allow_card') === '1' && stripe_on();
    return [
        'ref' => $b['ref'],
        'status' => $b['status'],
        'payment_status' => $b['payment_status'],
        'payment_label' => pay_label($b['payment_status']),
        'payment_method' => $b['payment_method'],
        'service' => $b['service_name'],
        'package' => $b['package_name'],
        'size' => $b['size_label'],
        'date' => nice_date($b['day']),
        'time' => nice_time($b['start_time']),
        'address' => booking_address($b),
        'name' => $b['name'],
        'email' => $b['email'],
        'items' => array_map(fn($i) => ['label' => $i['label'], 'amount' => $i['cents'] === null ? 'To be confirmed' : money((int) $i['cents'])], $items),
        'total' => $b['total_cents'] === null ? null : money((int) $b['total_cents']),
        'invoice' => $inv ? [
            'number' => $inv['number'],
            'issued' => short_day($inv['issued_on']),
            'due' => short_day($inv['due_on']),
            'state' => invoice_state($inv),
            'state_label' => invoice_state_label($inv),
            'total' => money((int) $inv['total_cents'], true),
            'paid' => money((int) $inv['paid_cents'], true),
            'balance' => money(invoice_balance($inv), true),
            'owed' => invoice_balance($inv) > 0,
            'sent' => !empty($inv['sent_at']),
            'pdf' => invoice_pdf_link($b),
        ] : null,
        // an open invoice can be paid online by card
        'pay_online' => $live && $inv && invoice_balance($inv) > 0 && stripe_on(),
        'pay_note' => $live && $inv && invoice_balance($inv) > 0 ? trim((string) setting('pay_instructions', '')) : '',
        // an unpaid card booking can be paid again by card, or switched to an invoice
        'can_pay' => $b['payment_method'] === 'card' && $b['payment_status'] !== 'paid' && $b['status'] === 'pending',
        'pay_card' => $card_ok,
        'pay_invoice' => setting('allow_invoice') === '1' || !$card_ok,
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
    return ($b['payment_method'] === 'card' ? 'Card online' : 'Invoice') . ', ' . strtolower(pay_label($b['payment_status']));
}

function booking_link(array $b): string
{
    return site_url('order.html?booking=' . $b['ref'] . '&t=' . $b['token']);
}

/* The customer's confirmation and the business's notice. With an invoice, the
   confirmation carries it as a PDF. */
function notify_booking(array $b, ?array $inv = null): void
{
    $quote = $b['total_cents'] === null;
    $first = h(first_name($b['name']));
    $owed = $inv && invoice_balance($inv) > 0;
    if ($quote) {
        $title = 'We received your booking request';
        $intro = ['Hi ' . $first . ', thanks for booking with us. Part of the price needs our confirmation first, so we\'ll review your request and email you the final price and an invoice. Your time is held for you.'];
    } elseif ($b['payment_status'] === 'paid') {
        $title = 'Your shoot is booked';
        $intro = ['Hi ' . $first . ', your payment went through and your shoot is confirmed. Here are the details' . ($inv ? ', and your paid invoice is attached.' : '.')];
    } else {
        $title = 'Your shoot is booked';
        $intro = ['Hi ' . $first . ', your shoot is confirmed. '
            . ($inv ? 'Your invoice ' . h($inv['number']) . ' is attached. It\'s due by ' . h(short_day($inv['due_on'])) . '.' : 'We\'ll email your invoice shortly.')];
        if ($owed) $intro = array_merge($intro, how_to_pay($b));
    }
    $after = ['Need to change something? Reply to this email or call ' . h(setting('phone')) . '.'];
    $button = $owed ? ['View and pay invoice', booking_link($b)] : ['View your booking', booking_link($b)];
    $rows = booking_rows($b);
    if ($inv) $rows['Invoice'] = $inv['number'] . ($owed ? ', due ' . short_day($inv['due_on']) : ', paid');
    $files = $inv ? [invoice_attachment($inv, $b)] : [];
    $ok = send_mail($b['email'], $title . ' (' . $b['ref'] . ')', email_text($title, $intro, $rows, $button, $after), email_html($title, $intro, $rows, $button, $after), setting('email'), $files,
        ['kind' => 'customer', 'type' => 'confirmation', 'key' => 'customer:confirmation:' . (int) $b['id'], 'booking_id' => (int) $b['id'], 'files_ref' => $inv ? ['invoice' => (int) $inv['id']] : null]);
    if ($ok && $inv && $owed) update('invoices', (int) $inv['id'], ['sent_at' => now_utc()]);
    log_event((int) $b['id'], $ok ? 'email' : 'email_failed', ($ok ? 'Confirmation' . ($inv ? ' and invoice ' . $inv['number'] : '') . ' emailed to ' : 'Could not email the confirmation to ') . $b['email'] . '.');

    // the business's alert
    $how = $quote ? 'price to confirm' : ($b['payment_status'] === 'paid' ? 'paid by card' : 'invoice requested');
    $bsubject = 'New booking, ' . $how . ': ' . $b['service_name'] . ', ' . short_day($b['day']) . ' (' . $b['ref'] . ')';
    $bintro = [h($b['name']) . ' booked ' . h($b['service_name']) . ' for ' . h(nice_date($b['day'])) . ' at ' . h(nice_time($b['start_time'])) . '. '
        . ($quote ? 'Part of the price needs confirming: set it on the booking, then send the invoice.'
            : ($b['payment_status'] === 'paid' ? 'They paid by card.' : 'They chose to pay by invoice' . ($inv ? ', and invoice ' . h($inv['number']) . ' was emailed to them.' : '.')))];
    $state = $inv ? invoice_state($inv) : '';
    $extra = $inv ? ['Invoice' => $inv['number'] . ', ' . ($owed && $state === 'open' ? 'due ' . short_day($inv['due_on'])
        : strtolower(invoice_state_label($inv)) . ($owed ? ', was due ' . short_day($inv['due_on']) : ''))] : [];
    notify_booking_alert('booking_new', 'booking_new:' . (int) $b['id'], $b, $bsubject, 'New booking from ' . $b['name'], $bintro, $extra);
}

/* The customer's receipt for a payment (in full or in part). The business's alert is
   notify_payment(). */
function send_paid_receipt(array $b, ?array $inv, ?array $p = null): void
{
    $full = !$inv || $inv['status'] === 'paid';
    $amount = $p ? (int) $p['amount_cents'] : (int) ($b['total_cents'] ?? 0);
    $title = 'Payment received';
    $intro = ['Hi ' . h(first_name($b['name'])) . ', thanks, we received your payment of ' . h(money($amount, true)) . ' for booking ' . h($b['ref']) . '.'
        . ($inv ? ($full ? ' Your invoice is paid in full; a copy is attached.' : ' The rest, ' . h(money(invoice_balance($inv), true)) . ', is due by ' . h(short_day($inv['due_on'])) . '.') : '')];
    $rows = ($inv ? invoice_rows($inv) : []) + ['Payment' => money($amount, true) . ($p ? ', ' . $p['method'] : '')] + booking_rows($b);
    $button = !$full ? ['View and pay invoice', booking_link($b)] : null;
    $files = $inv ? [invoice_attachment($inv, $b)] : [];
    $ok = send_mail($b['email'], $title . ' (' . $b['ref'] . ')', email_text($title, $intro, $rows, $button), email_html($title, $intro, $rows, $button), setting('email'), $files,
        ['kind' => 'customer', 'type' => 'receipt', 'key' => $p ? 'customer:receipt:' . (int) $p['id'] : null, 'booking_id' => (int) $b['id'], 'files_ref' => $inv ? ['invoice' => (int) $inv['id']] : null]);
    log_event((int) $b['id'], $ok ? 'email' : 'email_failed', ($ok ? 'Payment receipt emailed to ' : 'Could not email the receipt to ') . $b['email'] . '.');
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
    $inv = current_invoice($b);
    $owed = $inv && invoice_balance($inv) > 0;
    $button = $kind === 'cancelled' ? null : ($owed ? ['View and pay invoice', booking_link($b)] : ($kind === 'completed' ? null : ['View your booking', booking_link($b)]));
    $rows = $kind === 'completed' ? [] : booking_rows($b);
    $ok = send_mail($b['email'], $title . ' (' . $b['ref'] . ')', email_text($title, $paras, $rows, $button), email_html($title, $paras, $rows, $button), setting('email'), [],
        ['kind' => 'customer', 'type' => 'status_' . $kind, 'booking_id' => (int) $b['id']]);
    log_event((int) $b['id'], $ok ? 'email' : 'email_failed', ($ok ? 'Emailed the customer: ' : 'Could not email the customer: ') . strtolower($title) . '.');
    return $ok;
}

function first_name(string $name): string
{
    return explode(' ', trim($name))[0] ?: $name;
}
