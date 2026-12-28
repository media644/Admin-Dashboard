<?php
/* PayPal, through its REST API (Orders v2). Stripe can't take PayPal for a business in the
   United States, so PayPal is connected directly. The customer approves the payment on
   PayPal's page and comes back; the money is then captured here and checked again by
   PayPal's webhook.

   Off until PAYPAL_CLIENT_ID and PAYPAL_SECRET are set. PAYPAL_MODE is sandbox until it
   is changed to live. PAYPAL_WEBHOOK_ID checks that webhooks really come from PayPal. */
defined('CDI') || exit;

function paypal_on(): bool { return (string) cfg('PAYPAL_CLIENT_ID', '') !== '' && (string) cfg('PAYPAL_SECRET', '') !== ''; }
function paypal_live(): bool { return strtolower((string) cfg('PAYPAL_MODE', 'sandbox')) === 'live'; }

function paypal_base(): string
{
    return local_test_api('PAYPAL_API_BASE') ?? (paypal_live() ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com');
}

function paypal_token(): string
{
    static $token = null;
    if ($token !== null) return $token;
    $r = http_json('POST', paypal_base() . '/v1/oauth2/token', [
        'Authorization: Basic ' . base64_encode(cfg('PAYPAL_CLIENT_ID') . ':' . cfg('PAYPAL_SECRET')),
        'Content-Type: application/x-www-form-urlencoded',
    ], 'grant_type=client_credentials', 'PayPal');
    if (empty($r['data']['access_token'])) throw new RuntimeException('PayPal refused the sign in: ' . ($r['data']['error_description'] ?? 'HTTP ' . $r['status']));
    return $token = (string) $r['data']['access_token'];
}

/* One API call. A PayPal error is thrown with its issue (for example INSTRUMENT_DECLINED). */
function paypal(string $method, string $path, array|string|null $body = null, ?string $request_id = null): array
{
    if (!paypal_on()) throw new RuntimeException('PayPal is not set up');
    $headers = ['Authorization: Bearer ' . paypal_token(), 'Content-Type: application/json', 'Prefer: return=representation'];
    if ($request_id) $headers[] = 'PayPal-Request-Id: ' . $request_id;
    $r = http_json($method, paypal_base() . $path, $headers, is_array($body) ? json_encode($body, JSON_UNESCAPED_SLASHES) : ($body ?? ($method === 'POST' ? '{}' : null)), 'PayPal');
    if ($r['status'] >= 400) {
        $issue = $r['data']['details'][0]['issue'] ?? ($r['data']['name'] ?? 'HTTP ' . $r['status']);
        throw new RuntimeException('PayPal: ' . $issue . '. ' . ($r['data']['details'][0]['description'] ?? ($r['data']['message'] ?? '')));
    }
    return $r['data'];
}

/* A PayPal page to pay $amount for this booking. Returns [order id, address to send the
   customer to]. */
function paypal_order_for(array $b, int $amount): array
{
    $back = site_url('order.html?booking=' . $b['ref'] . '&t=' . $b['token']);
    $o = paypal('POST', '/v2/checkout/orders', [
        'intent' => 'CAPTURE',
        'purchase_units' => [[
            'custom_id' => $b['ref'],
            'description' => mb_substr(stripe_description($b), 0, 127),
            'amount' => ['currency_code' => 'USD', 'value' => number_format($amount / 100, 2, '.', '')],
        ]],
        'payment_source' => ['paypal' => ['experience_context' => [
            'brand_name' => mb_substr((string) setting('business_name'), 0, 127),
            'shipping_preference' => 'NO_SHIPPING',
            'user_action' => 'PAY_NOW',
            'return_url' => $back . '&paypal=1',
            'cancel_url' => $back . '&cancelled=1',
        ]]],
    ], 'order-' . $b['ref'] . '-' . $amount . '-' . intdiv(time(), 600));
    $url = '';
    foreach ($o['links'] ?? [] as $l) if (in_array($l['rel'] ?? '', ['payer-action', 'approve'], true)) $url = (string) $l['href'];
    if ($url === '' || empty($o['id'])) throw new RuntimeException('PayPal sent no payment page.');
    return [(string) $o['id'], $url];
}

/* The customer is back from PayPal: takes the payment they approved. Safe to call again. */
function paypal_capture(array $b): array
{
    $order = (string) ($b['paypal_order_id'] ?? '');
    if ($order === '' || !paypal_on()) return $b;
    try {
        $o = paypal('GET', '/v2/checkout/orders/' . rawurlencode($order));
        if (($o['status'] ?? '') === 'APPROVED') {
            if ($b['status'] === 'cancelled') return $b; // the time was released: nothing is taken
            $o = paypal('POST', '/v2/checkout/orders/' . rawurlencode($order) . '/capture', null, 'capture-' . $order);
        }
        return paypal_apply($b, $o);
    } catch (Throwable $e) {
        error_log('PayPal capture failed for ' . $b['ref'] . ': ' . $e->getMessage());
        if (str_contains($e->getMessage(), 'INSTRUMENT_DECLINED')) return mark_failed($b, '', 'PayPal couldn\'t charge the payment method.', 'paypal_declined:' . $order, false);
        return $b;
    }
}

/* Records what a PayPal order says was captured. */
function paypal_apply(array $b, array $o): array
{
    foreach ($o['purchase_units'] ?? [] as $unit) {
        foreach ($unit['payments']['captures'] ?? [] as $c) $b = paypal_apply_capture($b, $c);
    }
    return $b;
}

function paypal_apply_capture(array $b, array $c): array
{
    $id = (string) ($c['id'] ?? '');
    if ($id === '' || strtoupper((string) ($c['amount']['currency_code'] ?? 'USD')) !== 'USD') return $b;
    if (($c['status'] ?? '') === 'COMPLETED') return mark_paid($b, 'PayPal', $id, paypal_cents($c['amount']['value'] ?? '0'));
    if (($c['status'] ?? '') === 'PENDING') return mark_processing($b, $id);
    return $b;
}

function paypal_cents(string $value): int { return (int) round(((float) $value) * 100); }

/* Asks PayPal whether a webhook is really theirs. The event is passed on exactly as it
   came: written out again, its signature wouldn't match. */
function paypal_verify_webhook(string $payload): bool
{
    $webhook = (string) cfg('PAYPAL_WEBHOOK_ID', '');
    if ($webhook === '' || !paypal_on()) return false;
    $h = fn(string $k) => (string) ($_SERVER['HTTP_PAYPAL_' . $k] ?? '');
    $body = json_encode([
        'auth_algo' => $h('AUTH_ALGO'),
        'cert_url' => $h('CERT_URL'),
        'transmission_id' => $h('TRANSMISSION_ID'),
        'transmission_sig' => $h('TRANSMISSION_SIG'),
        'transmission_time' => $h('TRANSMISSION_TIME'),
        'webhook_id' => $webhook,
    ], JSON_UNESCAPED_SLASHES);
    $r = paypal('POST', '/v1/notifications/verify-webhook-signature', substr($body, 0, -1) . ',"webhook_event":' . $payload . '}');
    return ($r['verification_status'] ?? '') === 'SUCCESS';
}
