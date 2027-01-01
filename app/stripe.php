<?php
/* Stripe, through its REST API (https://docs.stripe.com/api), the same calls the
   official libraries make. Cards are typed into Stripe's own fields (the Payment Element on
   the booking page, or Stripe's Checkout page). A bank account's numbers are typed on the
   booking page, and Stripe's script sends them from the browser straight to Stripe. Card and
   account numbers never touch this server. The customer's bank is asked to confirm every card
   payment (3D Secure); Stripe's fields show that step too.

   The secret key comes from STRIPE_SECRET_KEY (environment or app/config.php). With no
   key, online payment is simply off. STRIPE_PUBLISHABLE_KEY (pk_...) lets the booking
   page show the card fields; without it, card payers go to Stripe's Checkout page. */
defined('CDI') || exit;

const STRIPE_API = 'https://api.stripe.com/v1/';
const STRIPE_VERSION = '2024-06-20';

function stripe_on(): bool
{
    return str_starts_with((string) cfg('STRIPE_SECRET_KEY', ''), 'sk_') || str_starts_with((string) cfg('STRIPE_SECRET_KEY', ''), 'rk_');
}

function stripe_test_mode(): bool
{
    return str_contains((string) cfg('STRIPE_SECRET_KEY', ''), '_test_');
}

/* The publishable key for Stripe's card fields on the booking page. Used only when it
   is from the same mode (test or live) as the secret key. */
function stripe_publishable_key(): string
{
    $pk = (string) cfg('STRIPE_PUBLISHABLE_KEY', '');
    if (!stripe_on() || !str_starts_with($pk, 'pk_')) return '';
    return str_contains($pk, '_test_') === stripe_test_mode() ? $pk : '';
}

/* What the payment is for, as the customer's bank and Stripe show it. */
function stripe_description(array $b): string
{
    return (is_deposit($b) && paid_so_far($b) <= 0 ? kind_word($b, 'Deposit', 'First payment') . ' for booking ' : 'Booking ') . $b['ref'] . ', ' . $b['service_name'];
}

/* On the booking page the customer types the routing and account number. Stripe then checks
   that the account is theirs: it sends 1 cent with a code, which takes 1 to 2 business days,
   and emails a link to enter that code. Only then is the payment taken. */
const STRIPE_ACH_TYPED = ['us_bank_account' => ['verification_method' => 'microdeposits']];
const BANK_CHECK_DAYS = 10; // as long as Stripe waits for the code

/* On Stripe's own page (payment links and invoices) the customer signs in to the bank
   instead, and the account is confirmed at once. */
const STRIPE_ACH_OPTIONS = ['us_bank_account' => ['verification_method' => 'instant']];

/* Whether bank payments can be offered: ticked in Settings, and ACH Direct Debit is switched on
   in the Stripe account itself. Asking for one when it's off would make Stripe refuse the
   whole payment page, for cards too. */
function ach_ready(): bool
{
    if (!stripe_on() || !setting_on('allow_ach')) return false;
    [$mode, $can] = explode('|', setting('stripe_ach')) + ['', ''];
    return $mode === (stripe_test_mode() ? 'test' : 'live') ? $can === '1' : ach_look();
}

/* Asks Stripe about it: with new keys, every hour and on the Go live page. */
function ach_look(): bool
{
    static $can = null;
    if ($can !== null) return $can;
    $mode = stripe_test_mode() ? 'test' : 'live';
    try {
        $can = false;
        foreach (stripe('GET', 'payment_method_configurations', ['limit' => 100])['data'] ?? [] as $c) {
            if (!empty($c['is_default']) && empty($c['application']) && !empty($c['us_bank_account']['available'])) $can = true;
        }
    } catch (Throwable $e) {
        error_log('Bank payments check failed: ' . $e->getMessage());
        $can = setting('stripe_ach') === $mode . '|1'; // no answer: as it was
    }
    try { save_setting('stripe_ach', $mode . '|' . ($can ? '1' : '0')); }
    catch (PDOException $e) { /* another visitor saved it in the same moment */ }
    return $can;
}

/* Asks the customer's bank to check a card payment before it goes through: a code by text
   or email, or a tap in the bank's app. How it asks is the bank's choice, and a card
   without 3D Secure is paid without the step. Apple Pay and Google Pay check with a face,
   a fingerprint or the phone's code instead. Switched on the Settings page. */
function stripe_card_options(): array
{
    return setting_on('card_verify') ? ['card' => ['request_three_d_secure' => 'challenge']] : [];
}

/* A payment for a new booking (the total or the deposit), paid on the booking page with
   Stripe's fields: a card, Apple Pay or Google Pay, or a US bank account. */
function stripe_intent_for(array $b): array
{
    $ach = $b['payment_method'] === 'ach';
    $amount = booking_due_now($b);
    $options = $ach ? STRIPE_ACH_TYPED : stripe_card_options();
    return stripe('POST', 'payment_intents', [
        'amount' => $amount,
        'currency' => 'usd',
        'payment_method_types' => [$ach ? 'us_bank_account' : 'card'],
        'description' => stripe_description($b),
        'metadata' => ['booking_ref' => $b['ref'], 'part' => is_deposit($b) ? 'deposit' : 'full'],
    ] + ($options ? ['payment_method_options' => $options] : []), 'intent-' . $b['ref'] . '-' . $b['payment_method'] . '-' . $amount . ($ach ? '-typed' : ($options ? '-check' : '')));
}

/* Why a payment didn't go through, for the history and the emails. Stripe words some
   reasons for programmers: those are said in plain words here. */
function stripe_why(array $error): string
{
    $why = (string) ($error['message'] ?? '');
    if (($error['code'] ?? '') === 'payment_intent_authentication_failure') return 'The bank\'s security check wasn\'t finished.';
    $check = [
        'payment_method_microdeposit_failed' => 'The 1 cent deposit didn\'t reach that account. Check the routing and account number.',
        'payment_method_microdeposit_verification_attempts_exceeded' => 'The code from the 1 cent deposit was wrong too many times.',
        'payment_method_microdeposit_verification_timeout' => 'The code from the 1 cent deposit wasn\'t entered in time.',
    ][$error['code'] ?? ''] ?? null;
    if ($check) return $check;
    return preg_match('/Payment(Intent|Method)|payment_method|\bAPI\b/', $why) ? 'The payment wasn\'t finished.' : $why;
}

/* How a Stripe payment was made, in words for the payment history. */
function stripe_how(array $pi): string
{
    $type = null;
    $wallet = null;
    try {
        $pm = $pi['payment_method'] ?? null;
        if (is_string($pm) && $pm !== '') $pm = stripe('GET', 'payment_methods/' . rawurlencode($pm));
        if (is_array($pm)) { $type = $pm['type'] ?? null; $wallet = $pm['card']['wallet']['type'] ?? null; }
    } catch (Throwable $e) {
        error_log('Payment method lookup failed: ' . $e->getMessage());
    }
    $type = $type ?? ($pi['payment_method_types'][0] ?? 'card');
    if ($wallet === 'apple_pay') return 'Apple Pay, Stripe';
    if ($wallet === 'google_pay') return 'Google Pay, Stripe';
    return ['us_bank_account' => 'bank account (ACH), Stripe', 'customer_balance' => 'bank transfer, Stripe'][$type] ?? 'card, Stripe';
}

/* Stops a payment that is no longer wanted, so it can't be paid later: one on the booking
   page (pi_...) or one on Stripe's own page (cs_...). */
function stripe_cancel_payment(?string $id): void
{
    if (!$id || !stripe_on()) return;
    try {
        if (str_starts_with($id, 'cs_')) {
            $s = stripe('GET', 'checkout/sessions/' . rawurlencode($id));
            if (($s['status'] ?? '') === 'open') stripe('POST', 'checkout/sessions/' . rawurlencode($id) . '/expire');
            return;
        }
        if (!str_starts_with($id, 'pi_')) return;
        $pi = stripe('GET', 'payment_intents/' . rawurlencode($id));
        if (in_array($pi['status'] ?? '', ['requires_payment_method', 'requires_confirmation', 'requires_action'], true)) {
            stripe('POST', 'payment_intents/' . rawurlencode($id) . '/cancel');
        }
    } catch (Throwable $e) {
        error_log('Could not cancel ' . $id . ': ' . $e->getMessage());
    }
}

/* For tests on a developer's own computer only: a stand in for a payment service's API,
   such as http://127.0.0.1:9000/. Any other address is ignored. */
function local_test_api(string $key): ?string
{
    $url = (string) cfg($key, '');
    return in_array(parse_url($url, PHP_URL_HOST), ['127.0.0.1', 'localhost'], true) ? $url : null;
}

/* Sends one request and reads a JSON reply: ['status' => 200, 'data' => [...]]. */
function http_json(string $method, string $url, array $headers, ?string $body, string $who): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 40,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    unset($ch);
    if ($raw === false) throw new RuntimeException('Could not reach ' . $who . ': ' . $err);
    $data = $raw === '' ? [] : json_decode((string) $raw, true);
    if (!is_array($data)) throw new RuntimeException($who . ' sent an unreadable reply (HTTP ' . $status . ')');
    return ['status' => $status, 'data' => $data];
}

/* Downloads a file, or null when there is none (yet). */
function http_file(string $url, array $headers, string $who): ?string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40, CURLOPT_SSL_VERIFYPEER => true]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    unset($ch);
    if ($raw === false) throw new RuntimeException('Could not reach ' . $who . ': ' . $err);
    return $status === 200 && $raw !== '' ? (string) $raw : null;
}

/* One API call. Returns the decoded object, or throws with Stripe's message. */
function stripe(string $method, string $path, array $params = [], ?string $idempotency_key = null): array
{
    if (!stripe_on()) throw new RuntimeException('Stripe is not set up');
    $url = (local_test_api('STRIPE_API_BASE') ?? STRIPE_API) . ltrim($path, '/');
    $body = http_build_query($params, '', '&', PHP_QUERY_RFC1738);
    if ($method === 'GET' && $body !== '') {
        $url .= '?' . $body;
        $body = '';
    }
    $headers = [
        'Authorization: Bearer ' . cfg('STRIPE_SECRET_KEY'),
        'Stripe-Version: ' . STRIPE_VERSION,
        'Content-Type: application/x-www-form-urlencoded',
    ];
    if ($idempotency_key) $headers[] = 'Idempotency-Key: ' . $idempotency_key;

    $r = http_json($method, $url, $headers, $method === 'GET' ? null : $body, 'Stripe');
    [$status, $data] = [$r['status'], $r['data']];
    if ($status >= 400) throw new RuntimeException('Stripe: ' . ($data['error']['message'] ?? ('HTTP ' . $status)));
    return $data;
}

/* Checks the Stripe-Signature header the way Stripe's libraries do: an HMAC SHA256 of
   "timestamp.payload" with the endpoint's signing secret, within 5 minutes. */
function stripe_verify_webhook(string $payload, string $header, string $secret, int $tolerance = 300): ?array
{
    if ($secret === '' || $header === '') return null;
    $time = null;
    $sigs = [];
    foreach (explode(',', $header) as $part) {
        [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
        if ($k === 't') $time = (int) $v;
        if ($k === 'v1') $sigs[] = $v;
    }
    if (!$time || !$sigs || abs(time() - $time) > $tolerance) return null;
    $expected = hash_hmac('sha256', $time . '.' . $payload, $secret);
    foreach ($sigs as $sig) {
        if (hash_equals($expected, $sig)) {
            $event = json_decode($payload, true);
            return is_array($event) ? $event : null;
        }
    }
    return null;
}

/* Lines a booking is charged for: [description, cents]. */
function booking_lines(array $b): array
{
    $lines = [];
    foreach (json_decode((string) $b['items'], true) ?: [] as $item) {
        if ($item['cents'] !== null && $item['cents'] > 0) $lines[] = [$item['label'], (int) $item['cents']];
    }
    if ((int) $b['travel_fee_cents'] > 0) $lines[] = [travel_label($b), (int) $b['travel_fee_cents']];
    if ((int) ($b['tax_cents'] ?? 0) > 0) $lines[] = ['Sales tax', (int) $b['tax_cents']];
    return $lines;
}

/* Stripe's own payment page: the secure payment link for a new booking, or (with $inv)
   for what is still owed on an invoice. It takes cards, wallets and, when that is on, a
   US bank account. */
function stripe_checkout_for(array $b, int $attempt = 1, ?array $inv = null): array
{
    $back = site_url('order.html?booking=' . $b['ref'] . '&t=' . $b['token']);
    $meta = ['booking_ref' => $b['ref']] + ($inv ? ['invoice_number' => $inv['number']] : []);
    $due = booking_due_now($b);
    if ($due <= 0) throw new RuntimeException('Nothing is due.');
    $types = [];
    if (setting_on('allow_card')) $types[] = 'card';
    if (ach_ready()) $types[] = 'us_bank_account';
    $params = [
        'mode' => 'payment',
        'customer_email' => $b['email'],
        'client_reference_id' => $b['ref'],
        'payment_method_types' => $types ?: ['card'],
        'metadata' => $meta,
        'payment_intent_data' => ['description' => ($inv ? 'Invoice ' . $inv['number'] . ', ' : '') . stripe_description($b), 'metadata' => $meta],
        'success_url' => $back . '&paid={CHECKOUT_SESSION_ID}',
        'cancel_url' => $back . '&cancelled=1',
        'expires_at' => time() + ($inv ? 23 * 3600 : 31 * 60),
        'adaptive_pricing' => ['enabled' => 'false'], // always US dollars, also for a customer abroad
        'wallet_options' => ['link' => ['display' => 'never']], // Link would bring Klarna: paying later is only our own, for residential
        'line_items' => [],
    ];
    $options = (in_array('card', $params['payment_method_types'], true) ? stripe_card_options() : []) + (in_array('us_bank_account', $types, true) ? STRIPE_ACH_OPTIONS : []);
    if ($options) $params['payment_method_options'] = $options;
    $whole = !$inv && !is_deposit($b) && $due === (int) $b['total_cents'];
    // Stripe's page has no lines below zero: with a discount the order is one line at its final price
    $less = array_values(array_filter(json_decode((string) $b['items'], true) ?: [], fn($i) => (int) ($i['cents'] ?? 0) < 0));
    $lines = $whole ? ($less ? [[$b['service_name'] . ($b['package_name'] ? ', ' . $b['package_name'] : '') . ' (' . implode(', ', array_column($less, 'label')) . ')', $due]] : booking_lines($b))
        : [[$inv ? 'Invoice ' . $inv['number'] . ' for booking ' . $b['ref'] . ((int) $inv['paid_cents'] > 0 ? ', amount still due' : '')
                 : deposit_percent(is_web($b)) . '% ' . kind_word($b, 'deposit', 'first payment') . ' for booking ' . $b['ref'] . ', ' . $b['service_name'], $due]];
    foreach ($lines as $i => [$label, $cents]) {
        $params['line_items'][$i] = [
            'quantity' => 1,
            'price_data' => ['currency' => 'usd', 'unit_amount' => $cents, 'product_data' => ['name' => mb_substr($label, 0, 250)]],
        ];
    }
    return stripe('POST', 'checkout/sessions', $params, 'checkout-' . ($inv['number'] ?? $b['ref']) . '-' . $due . '-' . $attempt);
}
