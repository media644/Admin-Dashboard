<?php
/* Stripe, through its REST API (https://docs.stripe.com/api), the same calls the
   official libraries make. Cards are entered on Stripe's own pages (Checkout and hosted
   invoices), so card numbers never touch this server.

   The secret key comes from STRIPE_SECRET_KEY (environment or app/config.php). With no
   key, online payment is simply off. */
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

/* One API call. Returns the decoded object, or throws with Stripe's message. */
function stripe(string $method, string $path, array $params = [], ?string $idempotency_key = null): array
{
    if (!stripe_on()) throw new RuntimeException('Stripe is not set up');
    $url = STRIPE_API . ltrim($path, '/');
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

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 40,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if ($method !== 'GET') curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($raw === false) throw new RuntimeException('Could not reach Stripe: ' . $err);
    $data = json_decode((string) $raw, true);
    if (!is_array($data)) throw new RuntimeException('Stripe sent an unreadable reply (HTTP ' . $status . ')');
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
    if ((int) $b['travel_fee_cents'] > 0) $lines[] = ['Travel fee, ' . $b['area_name'], (int) $b['travel_fee_cents']];
    return $lines;
}

function stripe_checkout_for(array $b, int $attempt = 1): array
{
    $params = [
        'mode' => 'payment',
        'customer_email' => $b['email'],
        'client_reference_id' => $b['ref'],
        'metadata' => ['booking_ref' => $b['ref']],
        'payment_intent_data' => [
            'description' => 'Booking ' . $b['ref'] . ', ' . $b['service_name'],
            'metadata' => ['booking_ref' => $b['ref']],
        ],
        'success_url' => site_url('order.html?booking=' . $b['ref'] . '&t=' . $b['token'] . '&paid={CHECKOUT_SESSION_ID}'),
        'cancel_url' => site_url('order.html?booking=' . $b['ref'] . '&t=' . $b['token'] . '&cancelled=1'),
        'expires_at' => time() + 31 * 60,
        'line_items' => [],
    ];
    foreach (booking_lines($b) as $i => [$label, $cents]) {
        $params['line_items'][$i] = [
            'quantity' => 1,
            'price_data' => ['currency' => 'usd', 'unit_amount' => $cents, 'product_data' => ['name' => mb_substr($label, 0, 250)]],
        ];
    }
    return stripe('POST', 'checkout/sessions', $params, 'checkout-' . $b['ref'] . '-' . $attempt);
}

/* Creates, finalizes and emails a Stripe invoice for the booking. */
function stripe_invoice_for(array $b): array
{
    $found = stripe('GET', 'customers', ['email' => $b['email'], 'limit' => 1]);
    $customer = $found['data'][0]['id'] ?? null;
    if (!$customer) {
        $customer = stripe('POST', 'customers', [
            'email' => $b['email'],
            'name' => $b['company'] ?: $b['name'],
            'phone' => $b['phone'] ?: null,
            'metadata' => ['contact_name' => $b['name']],
        ], 'customer-' . $b['ref'])['id'];
    }
    $days = max(1, (int) setting('invoice_days', '7'));
    $invoice = stripe('POST', 'invoices', [
        'customer' => $customer,
        'collection_method' => 'send_invoice',
        'days_until_due' => $days,
        'pending_invoice_items_behavior' => 'exclude',
        'description' => 'Booking ' . $b['ref'] . ': ' . $b['service_name'] . ' on ' . nice_date($b['day']) . ' at ' . nice_time($b['start_time']),
        'metadata' => ['booking_ref' => $b['ref']],
    ], 'invoice-' . $b['ref'] . '-' . substr(md5((string) $b['updated_at']), 0, 8));
    foreach (booking_lines($b) as $i => [$label, $cents]) {
        stripe('POST', 'invoiceitems', [
            'customer' => $customer,
            'invoice' => $invoice['id'],
            'amount' => $cents,
            'currency' => 'usd',
            'description' => mb_substr($label, 0, 250),
        ], 'item-' . $invoice['id'] . '-' . $i);
    }
    // Finalized without auto advance, then sent once here, so the customer gets one email.
    stripe('POST', 'invoices/' . $invoice['id'] . '/finalize', ['auto_advance' => 'false']);
    return stripe('POST', 'invoices/' . $invoice['id'] . '/send');
}
