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
require_once __DIR__ . '/checkout.php';
require_once __DIR__ . '/webhooks.php';
require_once __DIR__ . '/reminders.php';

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
        'payments' => pay_options(),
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
            AND (hold_until IS NULL OR status = 'confirmed' OR hold_until > ?)",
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

    $pay = pay_options();
    $method = (string) ($in['payment'] ?? '');
    if ($priced['total'] === null || $priced['total'] <= 0) $method = 'invoice'; // the price is confirmed first, then invoiced
    elseif (!isset(PAY_WAYS[$method]) || !$pay[$method]) throw new InvalidArgumentException('Choose how you would like to pay.');
    $plan = ($in['plan'] ?? '') === 'deposit' && $method !== 'invoice' && deposit_percent() > 0 ? 'deposit' : 'full';
    $net30 = $method === 'invoice' && ($in['terms'] ?? '') === 'net30' && $pay['net30'];
    $ein = clean($in['ein'] ?? '', 20);
    if ($ein !== '' && !preg_match('/^\d{2}-?\d{7}$/', $ein)) throw new InvalidArgumentException('Enter the EIN as 9 digits, like 12-3456789, or leave it empty.');
    if ($net30 && clean($in['company'] ?? '', 160) === '') throw new InvalidArgumentException('Enter your company name to ask for Net 30.');

    // Sales tax comes from Stripe Tax and the address. The amount must be the one the
    // customer saw: if a price changed meanwhile, they look at it again first.
    $tax = $priced['total'] === null ? null : tax_for(array_map(fn($l) => [$l[0], (int) $l[1]], price_lines_of($priced)), ['street' => $street, 'city' => $city, 'state' => $state, 'zip' => $zip]);
    $total = $priced['total'] === null ? null : $priced['total'] + (int) ($tax['cents'] ?? 0);
    if ($total !== null && isset($in['expect']) && (int) $in['expect'] !== $total) throw new PriceChanged('The total is now ' . money($total) . '. Check it, then place your order again.');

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
        'tax_cents' => $tax['cents'] ?? null,
        'tax_calc_id' => $tax['id'] ?? null,
        'total_cents' => $total,
        'payment_method' => $method,
        'pay_plan' => $plan,
        'deposit_cents' => $plan === 'deposit' ? deposit_of((int) $total) : null,
        'po_number' => $method === 'invoice' ? clean($in['po'] ?? '', 80) : null,
        'company_ein' => $method === 'invoice' ? $ein : null,
        'terms_status' => $net30 ? 'requested' : null,
        'request_id' => preg_match('/^[A-Za-z0-9-]{16,64}$/', (string) ($in['request_id'] ?? '')) ? (string) $in['request_id'] : null,
        'payment_status' => 'unpaid',
        // an ordinary invoice confirms the booking; everything else waits for money, a price or the owner
        'status' => $method === 'invoice' && $total !== null && !$net30 ? 'confirmed' : 'pending',
        'hold_until' => in_array($method, HELD_WAYS, true) ? gmdate('Y-m-d H:i:s', time() + HOLD_SECONDS) : null,
        'created_at' => $now,
        'updated_at' => $now,
    ];

    $id = with_booking_lock(function () use ($data, $day, $time, $priced) {
        if (!in_array($time, open_times($day, $priced['duration']), true)) {
            throw new InvalidArgumentException('That time was just taken or is no longer open. Please choose another time.');
        }
        for ($i = 0; $i < 5; $i++) {
            if (!row('SELECT id FROM bookings WHERE ref = ?', [$data['ref']])) break;
            $data['ref'] = 'CDI-' . random_code(6);
        }
        return insert('bookings', $data);
    });

    $b = booking_by_id($id);
    log_event($id, 'created', 'Ordered online, ' . ($b['total_cents'] === null ? 'price to confirm' : 'paying by ' . lcfirst(pay_way_label($method)) . ($plan === 'deposit' ? ', ' . deposit_percent() . '% deposit' : '') . ($net30 ? ', asked for Net 30' : '')) . '.');
    if ($tax && $tax['cents'] === null) log_event($id, 'attention', 'Sales tax couldn\'t be worked out for this order, so none was added.');
    return $b;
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
   Stripe's fields), redirect (go to Stripe's or PayPal's page), or neither (finished). */
function after_booking(array $b, bool $in_page = false): array
{
    $id = (int) $b['id'];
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
    if ($b['total_cents'] !== null && (int) $b['total_cents'] > 0 && $b['terms_status'] !== 'requested') {
        try {
            $inv = create_invoice($b);
            $b = booking_by_id($id);
        } catch (Throwable $e) {
            log_event($id, 'invoice_failed', 'Could not make the invoice: ' . $e->getMessage());
        }
    }
    notify_booking($b, $inv);
    return ['redirect' => null];
}

/* The next step of an order that was sent twice: the payment it already has. */
function resume_booking(array $b): array
{
    $pay = (string) $b['stripe_session_id'];
    if ($b['status'] === 'pending' && in_array($b['payment_method'], ['card', 'ach'], true)) {
        if (str_starts_with($pay, 'pi_')) {
            $pi = stripe('GET', 'payment_intents/' . rawurlencode($pay));
            return ['redirect' => null, 'client_secret' => $pi['client_secret'], 'amount' => (int) $pi['amount']];
        }
        if (str_starts_with($pay, 'cs_')) return ['redirect' => stripe('GET', 'checkout/sessions/' . rawurlencode($pay))['url'] ?? null];
    }
    if ($b['status'] === 'pending' && $b['payment_method'] === 'paypal' && $b['paypal_order_id']) {
        [$order, $url] = paypal_order_for($b, booking_due_now($b));
        update('bookings', (int) $b['id'], ['paypal_order_id' => $order, 'updated_at' => now_utc()]);
        return ['redirect' => $url];
    }
    return ['redirect' => null];
}

/* Makes a new invoice for the booking and emails it. Used from the admin. */
function issue_invoice(array $b, string $by): array
{
    if ($b['payment_status'] === 'paid' && $b['total_cents'] !== null && ($inv = current_invoice($b)) && (int) $inv['total_cents'] === (int) $b['total_cents']) {
        throw new InvalidArgumentException('This booking is already paid.');
    }
    if (($b['terms_status'] ?? '') === 'requested') throw new InvalidArgumentException('This customer asked for Net 30. Approve or decline that first; the invoice then goes out by itself.');
    $inv = create_invoice($b, $by);
    $b = booking_by_id((int) $b['id']);
    if ($b['status'] === 'pending') {
        update('bookings', (int) $b['id'], ['status' => 'confirmed', 'hold_until' => null, 'updated_at' => now_utc()]);
        $b = booking_by_id((int) $b['id']);
    }
    $sent = $inv['status'] === 'paid' ? false : send_invoice_email($b, $inv, 'new');
    return [$b, $inv, $sent];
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
    $first = $b['status'] === 'pending' && $b['payment_method'] !== 'invoice'; // ordered online, waiting for its first payment
    $was = $b['payment_status'];
    if ($reference !== '' && row('SELECT id FROM payments WHERE booking_id = ? AND reference = ?', [$id, $reference])) return $b;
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
        return $b;
    }
    if ($first && ($full || $deposit) && $email) {
        // an online order just paid: the confirmation, and the business's new booking alert
        notify_booking($b, $inv);
        if ($b['payment_method'] === 'transfer') notify_payment($b, $inv, $p, $by); // that order was announced earlier
        return $b;
    }
    if ($email) send_paid_receipt($b, $inv, $p);
    notify_payment($b, $inv, $p, $by);
    return $b;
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
    $stale = rows("SELECT * FROM bookings WHERE status = 'pending' AND payment_method IN ('card', 'ach', 'paypal') AND payment_status IN ('unpaid', 'pending', 'failed')
                   AND hold_until IS NOT NULL AND hold_until < ? ORDER BY id LIMIT 5",
                  [gmdate('Y-m-d H:i:s', time() - 5 * 60)]);
    foreach ($stale as $b) {
        try {
            if ($b['payment_method'] === 'paypal') $now = paypal_capture($b);
            else {
                $now = check_checkout($b, (string) $b['stripe_session_id']);
                if ($now['status'] === 'pending') stripe_cancel_payment($b['stripe_session_id']);
            }
            if ($now['status'] !== 'pending') continue; // it was paid
        } catch (Throwable $e) {
            error_log('Stale hold check failed for ' . $b['ref'] . ': ' . $e->getMessage());
            continue;
        }
        expire_booking($b, 'The payment wasn\'t finished in time, so the booking was cancelled and the time released.');
    }
    $late = rows("SELECT * FROM bookings WHERE payment_status = 'awaiting_transfer' AND status <> 'cancelled' AND pay_by IS NOT NULL AND pay_by < ? ORDER BY id LIMIT 5", [now_local()->format('Y-m-d')]);
    foreach ($late as $b) {
        update('bookings', (int) $b['id'], ['payment_status' => 'expired', 'updated_at' => now_utc()]);
        log_event((int) $b['id'], 'attention', 'The bank transfer didn\'t arrive by ' . short_day($b['pay_by']) . '.');
        notify_booking_alert('payment_problem', 'transfer_late:' . (int) $b['id'] . ':' . $b['pay_by'], $b, 'Transfer not received: ' . $b['ref'] . ', ' . $b['name'], 'A bank transfer hasn\'t arrived',
            ['The transfer for booking ' . h($b['ref']) . ' was expected by ' . h(short_day($b['pay_by'])) . '. The time is still held: contact the customer, or cancel the booking to free it. If the money comes later, it\'s recorded as usual.']);
    }
}

/* Cancels an unpaid online order and frees its time. */
function expire_booking(array $b, string $why, bool $tell = true): void
{
    update('bookings', (int) $b['id'], ['status' => 'cancelled', 'payment_status' => 'expired', 'hold_until' => null, 'updated_at' => now_utc()]);
    log_event((int) $b['id'], 'released', $why);
    if ($tell) notify_cancelled_unpaid($b, $why);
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
    return [
        'ref' => $b['ref'],
        'status' => $b['status'],
        'payment_status' => $b['payment_status'],
        'payment_label' => pay_label($b['payment_status']),
        'payment_method' => $b['payment_method'],
        'payment_way' => pay_way_label($b['payment_method']),
        'plan' => $b['pay_plan'],
        'deposit' => is_deposit($b) ? money((int) $b['deposit_cents'], true) : null,
        'deposit_paid' => is_deposit($b) && $paid >= (int) $b['deposit_cents'],
        'paid_total' => money($paid, true),
        'due_now' => $due > 0 ? money($due, true) : null,
        'terms' => ['request' => $b['terms_status'] ?? null, 'net30' => ($b['terms'] ?? '') === 'net30'],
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
        'pay_note' => $live && $inv && invoice_balance($inv) > 0 ? trim((string) setting('pay_instructions', '')) : '',
        // paying online for what is owed, or finishing an order's payment
        'can_pay' => $waiting,
        'pay_ways' => $waiting || $can_owe ? array_values(array_filter([
            $pay['card'] || $pay['ach'] ? 'card' : null,
            $pay['paypal'] ? 'paypal' : null,
            $waiting && $pay['invoice'] && !is_deposit($b) ? 'invoice' : null,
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
        'Date' => $p['date'],
        'Time' => $p['time'] . ' Eastern Time',
        'Address' => $p['address'],
    ];
    $lines = [];
    foreach ($p['items'] as $i) $lines[] = $i['label'] . ': ' . $i['amount'];
    $rows['Price'] = implode("\n", $lines);
    $rows['Total'] = $p['total'] ?? 'To be confirmed';
    if (is_deposit($b)) $rows['Deposit'] = money((int) $b['deposit_cents'], true) . ' (' . ($p['deposit_paid'] ? 'paid' : 'not paid yet') . ', not refundable)';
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
    $terms = ['requested' => ', Net 30 asked for', 'approved' => ', Net 30'][$b['terms_status'] ?? ''] ?? '';
    return pay_way_label($b['payment_method']) . $terms . ', ' . strtolower(pay_label($b['payment_status']));
}

function booking_link(array $b): string
{
    return site_url('order.html?booking=' . $b['ref'] . '&t=' . $b['token']);
}

/* What a deposit means, in one sentence. */
function deposit_words(array $b, ?array $inv): string
{
    return 'Your deposit isn\'t refundable. The rest' . ($inv ? ', ' . h(money(invoice_balance($inv), true)) . ',' : '') . ' is due before we deliver your finished media.';
}

/* Where to send a transfer, as rows for an email. */
function transfer_rows(array $t): array
{
    $rows = ['Amount to send' => money((int) $t['amount'], true), 'Payment reference' => $t['reference']];
    foreach ($t['accounts'] as $a) $rows[$a['title']] = implode("\n", array_map(fn($r) => $r[0] . ': ' . $r[1], $a['rows']));
    return $rows;
}

/* The customer's confirmation and the business's notice. With an invoice, the
   confirmation carries it as a PDF. */
function notify_booking(array $b, ?array $inv = null): void
{
    $id = (int) $b['id'];
    $pay = $b['payment_status'];
    $hi = 'Hi ' . h(first_name($b['name'])) . ', ';
    $owed = $inv && invoice_balance($inv) > 0;
    $state = $b['total_cents'] === null ? 'quote' : (($b['terms_status'] ?? '') === 'requested' ? 'net30' : ($pay === 'paid' ? 'paid' : ($pay === 'deposit_paid' ? 'deposit'
        : ($pay === 'processing' ? 'processing' : ($pay === 'awaiting_transfer' ? 'transfer' : 'invoice')))));
    $transfer = $state === 'transfer' ? transfer_of($b) : null;
    $button = ['View your booking', booking_link($b)];
    $rows = booking_rows($b);
    $title = 'Your shoot is booked';
    switch ($state) {
        case 'quote':
            $title = 'We received your booking request';
            $intro = [$hi . 'thanks for booking with us. Part of the price needs our confirmation first, so we\'ll review your request and email you the final price and an invoice. Your time is held for you.'];
            break;
        case 'net30':
            $title = 'We received your booking request';
            $intro = [$hi . 'thanks for booking with us. You asked to pay within 30 days (Net 30). We\'ll look at that and email you our answer with your invoice. Your time is held for you.'];
            break;
        case 'paid':
            $intro = [$hi . 'your payment went through and your shoot is confirmed. Here are the details' . ($inv ? ', and your paid invoice is attached.' : '.')];
            break;
        case 'deposit':
            $intro = [$hi . 'your deposit of ' . h(money((int) $inv['paid_cents'], true)) . ' went through and your shoot is confirmed. ' . deposit_words($b, $inv) . ' You can pay it any time with the button below.'];
            $button = ['Pay the rest', booking_link($b)];
            break;
        case 'processing':
            $intro = [$hi . 'your shoot is confirmed, and your ' . ($b['payment_method'] === 'paypal' ? 'PayPal' : 'bank') . ' payment of ' . h(money(booking_due_now($b), true)) . ' is on its way. '
                . ($b['payment_method'] === 'paypal' ? 'PayPal is still checking it.' : 'Banks take up to 4 business days.') . ' We\'ll email your receipt when it arrives.'
                . (is_deposit($b) ? ' ' . deposit_words($b, null) : '')];
            break;
        case 'transfer':
            $title = 'Your time is held. Please send your transfer';
            $intro = [$hi . 'thanks for booking with us. Send ' . h(money((int) ($transfer['amount'] ?? 0), true)) . ' by bank or wire transfer to the account below' . ($b['pay_by'] ? ' by ' . h(short_day($b['pay_by'])) : '')
                . ', with the reference, so we can match it. Your booking is confirmed when the money arrives.' . (is_deposit($b) ? ' ' . deposit_words($b, null) : '')];
            if ($transfer) $rows = transfer_rows($transfer) + $rows;
            break;
        default:
            $net30 = ($b['terms'] ?? '') === 'net30';
            $intro = [$hi . 'your shoot is confirmed. ' . ($net30 ? 'We approved your request to pay within 30 days (Net 30). ' : (($b['terms_status'] ?? '') === 'declined' ? 'We can\'t offer 30 days on this order, so our usual terms apply. ' : ''))
                . ($inv ? 'Your invoice ' . h($inv['number']) . ' is attached. It\'s due by ' . h(short_day($inv['due_on'])) . '.' : 'We\'ll email your invoice shortly.')];
            if ($owed) { $intro = array_merge($intro, how_to_pay($b)); $button = ['View and pay invoice', booking_link($b)]; }
    }
    $after = ['Need to change something? Reply to this email or call ' . h(setting('phone')) . '.'];
    if ($inv) $rows['Invoice'] = $inv['number'] . ($owed ? ($state === 'deposit' ? ', ' . money(invoice_balance($inv), true) . ' still to pay' : ', due ' . short_day($inv['due_on'])) : ', paid');
    $files = $inv ? [invoice_attachment($inv, $b)] : [];
    // a transfer order gets two emails: where to send the money, then the confirmation
    $key = 'customer:' . (in_array($state, ['transfer', 'net30', 'quote'], true) ? $state : 'confirmation') . ':' . $id;
    $ok = send_mail($b['email'], $title . ' (' . $b['ref'] . ')', email_text($title, $intro, $rows, $button, $after), email_html($title, $intro, $rows, $button, $after), setting('email'), $files,
        ['kind' => 'customer', 'type' => 'confirmation', 'key' => $key, 'booking_id' => $id, 'files_ref' => $inv ? ['invoice' => (int) $inv['id']] : null]);
    if ($ok && $inv && $owed) update('invoices', (int) $inv['id'], ['sent_at' => now_utc()]);
    log_event($id, $ok ? 'email' : 'email_failed', ($ok ? 'Confirmation' . ($inv ? ' and invoice ' . $inv['number'] : '') . ' emailed to ' : 'Could not email the confirmation to ') . $b['email'] . '.');

    // the business's alert
    $way = pay_way_label($b['payment_method']);
    $how = ['quote' => 'price to confirm', 'net30' => 'asks for Net 30', 'paid' => 'paid', 'deposit' => 'deposit paid', 'processing' => 'bank payment on its way',
        'transfer' => 'waiting for a transfer', 'invoice' => 'invoice requested'][$state];
    $say = [
        'quote' => 'Part of the price needs confirming: set it on the order, then send the invoice.',
        'net30' => 'They asked to pay within 30 days. Approve or decline that on the order; the invoice then goes out by itself.',
        'paid' => 'They paid in full (' . h($way) . ').',
        'deposit' => 'They paid the deposit (' . h($way) . '). ' . ($inv ? h(money(invoice_balance($inv), true)) . ' is due before you deliver the media.' : ''),
        'processing' => 'They paid from their bank account. It can take up to 4 business days to arrive, so don\'t deliver the media until it\'s marked paid.',
        'transfer' => 'They\'ll send a bank or wire transfer. The time is held until it arrives.',
        'invoice' => 'They chose to pay by invoice' . ($inv ? ', and invoice ' . h($inv['number']) . ' was emailed to them.' : '.'),
    ][$state];
    $istate = $inv ? invoice_state($inv) : '';
    $extra = $inv ? ['Invoice' => $inv['number'] . ', ' . ($owed && $istate === 'open' ? 'due ' . short_day($inv['due_on'])
        : strtolower(invoice_state_label($inv)) . ($owed ? ', was due ' . short_day($inv['due_on']) : ''))] : [];
    notify_booking_alert('booking_new', 'booking_new:' . $id, $b, 'New order, ' . $how . ': ' . $b['service_name'] . ', ' . short_day($b['day']) . ' (' . $b['ref'] . ')', 'New order from ' . $b['name'],
        [h($b['name']) . ' booked ' . h($b['service_name']) . ' for ' . h(nice_date($b['day'])) . ' at ' . h(nice_time($b['start_time'])) . '. ' . $say], $extra);
}

/* A bank payment failed after the booking was made: the customer pays again. */
function send_payment_failed_email(array $b): void
{
    $title = 'Your bank payment didn\'t go through';
    $intro = ['Hi ' . h(first_name($b['name'])) . ', your bank didn\'t complete the payment for booking ' . h($b['ref']) . '. Nothing was taken. Please pay again with the button below, from the same account, another account or a card.'];
    $rows = ['Amount due' => money(booking_due_now($b), true)] + booking_rows($b);
    $button = ['Pay now', booking_link($b)];
    $ok = send_mail($b['email'], $title . ' (' . $b['ref'] . ')', email_text($title, $intro, $rows, $button), email_html($title, $intro, $rows, $button), setting('email'), [],
        ['kind' => 'customer', 'type' => 'payment_failed', 'booking_id' => (int) $b['id']]);
    log_event((int) $b['id'], $ok ? 'email' : 'email_failed', ($ok ? 'Emailed the customer a link to pay again: ' : 'Could not email the customer about the failed payment: ') . $b['email'] . '.');
}

/* The customer's receipt for a payment (in full or in part). The business's alert is
   notify_payment(). */
function send_paid_receipt(array $b, ?array $inv, ?array $p = null): void
{
    $full = !$inv || $inv['status'] === 'paid';
    $amount = $p ? (int) $p['amount_cents'] : (int) ($b['total_cents'] ?? 0);
    $title = 'Payment received';
    $intro = ['Hi ' . h(first_name($b['name'])) . ', thanks, we received your payment of ' . h(money($amount, true)) . ' for booking ' . h($b['ref']) . '.'
        . ($inv ? ($full ? ' Your invoice is paid in full; a copy is attached.' : (is_deposit($b) ? ' ' . deposit_words($b, $inv) : ' The rest, ' . h(money(invoice_balance($inv), true)) . ', is due by ' . h(short_day($inv['due_on'])) . '.')) : '')];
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
