<?php
/* Checkout: which ways to pay are on, what is due now (in full or a deposit), sales tax,
   bank transfers, and what a payment does to its booking. Payments are in US dollars.

   Every amount is worked out here from the database. A booking counts as paid only when
   Stripe or PayPal says so (a verified webhook, or asking them directly), or when the
   owner records money that arrived.

   A booking's payment_method is one of:
     card      card, Apple Pay or Google Pay, through Stripe
     ach       bank account, ACH Direct Debit through Stripe (a 1 cent check first, then up to 4 business days)
     transfer  the customer sends a bank or wire transfer. Not offered: the client wants one
               way to pay by bank, and that is ach (December 29, 2026)
     paypal    PayPal
     paylater  Book now, pay later: residential real estate only, an invoice due in 30 days
     contact   Pay Later – We Will Contact You: construction progress and web development only
               (the client's decision, December 30, 2026). The order is booked without a payment
               and waits as "Awaiting payment discussion" until the owner has talked it through
               with the customer and makes the invoice, or records a payment
     invoice   an invoice due at booking, for an order whose price had to be confirmed first.
               Customers can't choose it

   A QR code on the page is a card order too: the code opens the order on the customer's
   phone, which pays on Stripe's page (card, Apple Pay or Google Pay).

   With a price that still has to be confirmed nothing can be paid yet. pay_wish then keeps
   how the customer would like to pay, and the invoice carries the link to do it. */
defined('CDI') || exit;

require_once __DIR__ . '/paypal.php';

const PAY_WAYS = ['card' => 'Card', 'ach' => 'Bank account (ACH)', 'transfer' => 'Bank or wire transfer', 'paypal' => 'PayPal', 'invoice' => 'Invoice', 'paylater' => 'Book now, pay later',
    'contact' => 'Pay Later – We Will Contact You'];
const CONTACT_SERVICES = ['construction', 'web-development']; // the only services with Pay Later – We Will Contact You
const PAYLATER_SERVICE = 'residential'; // the only service that can be booked now and paid later
const WISH_WAYS = ['card' => 'card', 'ach' => 'bank account', 'paypal' => 'PayPal']; // for an order whose price isn't final
const HELD_WAYS = ['card', 'ach', 'paypal']; // paid straight away: the time is held for 40 minutes meanwhile
const HOLD_SECONDS = 40 * 60;
const SCAN_SECONDS = 30 * 60; // a QR code: Stripe's page stays open a minute longer

function pay_way_label(string $way): string { return PAY_WAYS[$way] ?? ucfirst($way); }

/* ---------- what is on ---------- */
/* What is paid first, in percent. Websites have their own (web.php). */
function deposit_percent(bool $web = false): int { return $web ? web_deposit_percent() : max(0, min(90, (int) setting('deposit_percent', '0'))); }

function paylater_days(): int { return max(1, min(90, (int) setting('paylater_days', '30'))); }

/* Can this service be booked now and paid later? Checked here for every order, whatever
   the page showed. */
function paylater_for(string $service): bool { return $service === PAYLATER_SERVICE && setting_on('allow_paylater'); }

/* Can this service be ordered with Pay Later – We Will Contact You? */
function contact_for(string $service): bool { return in_array($service, CONTACT_SERVICES, true) && setting_on('allow_contact'); }

/* Booked without paying, and not talked through with the customer yet? */
function to_discuss(array $b): bool { return $b['payment_status'] === 'discuss'; }

function setting_on(string $key, string $default = '1'): bool { return (string) setting($key, $default) === '1'; }

/* The business's own bank account for transfers, typed in Settings as "Label: value"
   lines, as [label, value] rows. */
function own_bank_rows(): array
{
    $rows = [];
    foreach (lines_of(setting('bank_details', '')) as $line) {
        [$label, $value] = array_map('trim', array_pad(explode(':', $line, 2), 2, ''));
        $rows[] = $value === '' ? ['Details', $label] : [$label, $value];
    }
    return $rows;
}

function transfer_by_stripe(): bool { return stripe_on() && setting('transfer_via', 'stripe') !== 'own'; }

function pay_options(): array
{
    $card = setting_on('allow_card') && stripe_on();
    $ways = [
        'card' => $card,
        'wallets' => $card && setting_on('allow_wallets') && stripe_publishable_key() !== '',
        'scan' => $card && setting_on('allow_scan'),
        'ach' => ach_ready(),
        'transfer' => setting_on('allow_transfer', '0') && (transfer_by_stripe() || own_bank_rows()),
        'paypal' => setting_on('allow_paypal') && paypal_on(),
    ];
    return $ways + [
        'invoice' => false,
        'net30' => false,
        'paylater' => setting_on('allow_paylater'),
        'paylater_service' => PAYLATER_SERVICE,
        'paylater_days' => paylater_days(),
        'contact' => setting_on('allow_contact'),
        'contact_services' => CONTACT_SERVICES,
        'transfer_days' => transfer_days(),
        'card_verify' => setting_on('card_verify'),
        'coupon' => coupon_code() !== '', // whether there is one, never the code itself
        'texts' => sms_ready() && auto_on('sms_payment'), // the order page then says that payments are texted
        'deposit_percent' => deposit_percent(),
        'web_deposit_percent' => web_deposit_percent(),
        'sales_tax' => tax_on(),
        'test_mode' => (stripe_on() && stripe_test_mode()) || (paypal_on() && !paypal_live()),
        // lets the booking page show Stripe's own fields (public by design)
        'publishable_key' => $card || $ways['ach'] ? stripe_publishable_key() : '',
    ];
}

function transfer_days(): int { return max(1, min(30, (int) setting('transfer_days', '5'))); }

/* ---------- amounts ---------- */
function deposit_of(int $total, bool $web = false): int { return (int) round($total * deposit_percent($web) / 100); }

function paid_so_far(array $b): int
{
    return (int) (row('SELECT SUM(amount_cents) AS s FROM payments WHERE booking_id = ?', [(int) $b['id']])['s'] ?? 0);
}

function is_deposit(array $b): bool { return ($b['pay_plan'] ?? 'full') === 'deposit' && (int) ($b['deposit_cents'] ?? 0) > 0; }

/* What the customer pays next: the deposit, or everything still owed. */
function booking_due_now(array $b): int
{
    if ($b['total_cents'] === null) return 0;
    $inv = current_invoice($b);
    $paid = $inv ? (int) $inv['paid_cents'] : max(0, paid_so_far($b));
    $owed = max(0, ($inv ? (int) $inv['total_cents'] : (int) $b['total_cents']) - $paid);
    if (is_deposit($b) && $paid < (int) $b['deposit_cents']) return min($owed, (int) $b['deposit_cents'] - $paid);
    return $owed;
}

/* The payment status a booking has from its invoice and payments alone. */
function settled_status(array $b): string
{
    $inv = current_invoice($b);
    if (!$inv) return 'unpaid';
    if ($inv['status'] === 'paid') return 'paid';
    if (invoice_state($inv) === 'overdue') return 'overdue';
    return is_deposit($b) && (int) $inv['paid_cents'] >= (int) $b['deposit_cents'] ? 'deposit_paid' : 'pending';
}

/* Why the finished media shouldn't go out yet (or the website go live), or null when it may. */
function delivery_block(array $b): ?string
{
    if ($b['total_cents'] === null) return 'The price isn\'t confirmed yet.';
    if ($b['payment_status'] === 'disputed') return 'The payment is disputed.';
    if ($b['payment_status'] === 'refunded') return 'The payment was refunded.';
    if ($b['payment_status'] === 'processing') return 'The bank payment is still processing.';
    if (to_discuss($b)) return 'Awaiting payment discussion: ' . money((int) $b['total_cents'], true) . ' isn\'t paid or invoiced yet.';
    if ($b['payment_status'] === 'paid' || (int) $b['total_cents'] === 0) return null;
    if (is_pay_after($b)) return null; // Net 30 or pay later: delivered first, paid later
    $inv = current_invoice($b);
    return money($inv ? invoice_balance($inv) : (int) $b['total_cents'], true) . ' is still owed.';
}

/* ---------- sales tax (Stripe Tax) ----------
   Stripe works the tax out from the shoot address (or the business address, for a website) and the places where the business is
   registered to collect it (set up in the Stripe dashboard, under Tax). No rate is kept
   here. With no registration for the address, Stripe answers $0. */
function tax_on(): bool { return stripe_on() && setting_on('stripe_tax'); }

/* $lines: [label, cents]. Null when tax is off; otherwise ['cents' => int or null, 'id'];
   cents is null when Stripe couldn't work it out (the owner is told once a day). */
function tax_for(array $lines, array $address, bool $web = false): ?array
{
    if (!tax_on()) return null;
    $params = [
        'currency' => 'usd',
        'customer_details' => [
            'address' => ['line1' => $address['street'], 'city' => $address['city'], 'state' => $address['state'], 'postal_code' => $address['zip'], 'country' => 'US'],
            'address_source' => 'shipping',
        ],
        'line_items' => [],
    ];
    $code = trim((string) setting($web ? 'web_tax_code' : 'stripe_tax_code', ''));
    foreach (net_lines(array_values($lines)) as $i => [$label, $cents]) {
        if ((int) $cents <= 0) continue;
        $params['line_items'][] = ['amount' => (int) $cents, 'reference' => ($i + 1) . '. ' . mb_substr($label, 0, 200), 'tax_behavior' => 'exclusive'] + ($code !== '' ? ['tax_code' => $code] : []);
    }
    if (!$params['line_items']) return ['cents' => 0, 'id' => null];
    try {
        $calc = stripe('POST', 'tax/calculations', $params);
        return ['cents' => (int) ($calc['tax_amount_exclusive'] ?? 0), 'id' => $calc['id'] ?? null];
    } catch (Throwable $e) {
        error_log('Stripe Tax: ' . $e->getMessage());
        notify_admin('payment_problem', 'tax:' . now_local()->format('Y-m-d'), 'Sales tax couldn\'t be worked out', 'Stripe Tax isn\'t working',
            ['Stripe couldn\'t work out sales tax for an order, so no tax was added. Finish the Tax setup in your Stripe dashboard, or switch Stripe Tax off in Settings.'],
            ['Stripe says' => $e->getMessage()], ['Open Settings', app_url('admin/settings.php')]);
        return ['cents' => null, 'id' => null];
    }
}

/* Saves the tax as collected in Stripe Tax's reports, once a booking is paid in full. */
function tax_record(array $b): void
{
    if (!tax_on() || empty($b['tax_calc_id']) || !empty($b['tax_txn_id'])) return;
    try {
        $t = stripe('POST', 'tax/transactions/create_from_calculation', ['calculation' => $b['tax_calc_id'], 'reference' => $b['ref']], 'tax-' . $b['ref'] . '-' . $b['tax_calc_id']);
        update('bookings', (int) $b['id'], ['tax_txn_id' => (string) $t['id']]);
    } catch (Throwable $e) {
        error_log('Stripe Tax record failed for ' . $b['ref'] . ': ' . $e->getMessage());
        log_event((int) $b['id'], 'attention', 'The sales tax couldn\'t be added to Stripe\'s tax reports: ' . $e->getMessage());
    }
}

function tax_reverse(array $b): void
{
    if (!stripe_on() || empty($b['tax_txn_id'])) return;
    try {
        stripe('POST', 'tax/transactions/create_reversal', ['mode' => 'full', 'original_transaction' => $b['tax_txn_id'], 'reference' => $b['ref'] . '-refund'], 'taxback-' . $b['ref']);
        update('bookings', (int) $b['id'], ['tax_txn_id' => null, 'tax_calc_id' => null]);
    } catch (Throwable $e) {
        error_log('Stripe Tax reversal failed for ' . $b['ref'] . ': ' . $e->getMessage());
        log_event((int) $b['id'], 'attention', 'The refunded sales tax couldn\'t be taken off Stripe\'s tax reports: ' . $e->getMessage());
    }
}

/* ---------- the thank you coupon ----------
   One code for everyone who has booked before (the client's Creative Process: "a 10% off
   coupon code to use on your next service"). It goes out with every booking confirmation
   (the client, January 1, 2027) and is typed with the details on the order page. It takes its percent off the
   package and the add ons, not off a travel fee, and is a line of its own on the order.
   Code and percent are in Settings; without a code there is no coupon. */
function coupon_clean(string $s): string { return strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $s), 0, 20)); }
function coupon_code(): string { return coupon_clean((string) setting('coupon_code', 'CDI10')); }
function coupon_percent(): int { return max(1, min(90, (int) setting('coupon_percent', '10'))); }

/* The sentence in the email, or '' without a coupon. */
function coupon_words(): string
{
    return coupon_code() === '' ? '' : 'As a thank you for choosing us, here is ' . coupon_percent() . '% off your next service. Your coupon code is ' . coupon_code() . '. Enter it with your details on your next order, with the same email address.';
}

/* The same for an email: the code stands out, so it's easy to find and copy. */
function coupon_html(): string
{
    return coupon_code() === '' ? '' : 'As a thank you for choosing us, here is ' . coupon_percent() . '% off your next service. Your coupon code:<br>'
        . '<span style="display:inline-block;margin:10px 0;padding:10px 20px;border:2px dashed #000;border-radius:10px;font-size:20px;font-weight:700;letter-spacing:2px">' . h(coupon_code()) . '</span><br>'
        . 'To use it, enter the code with your details on your next order, with the same email address.';
}

/* The coupon as a line in the details, when the owner's own words for this email leave it out. */
function coupon_row(string $template, array $b): array
{
    $words = email_template(template_for($template, $b))['body'];
    return coupon_code() === '' || str_contains($words, '{coupon}') || str_contains($words, coupon_code()) ? [] : ['Coupon code' => coupon_code() . ', ' . coupon_percent() . '% off your next service'];
}

/* Why this code can't be used by this customer, or '' when it can. */
function coupon_problem(string $code, string $email, string $phone): string
{
    if (coupon_code() === '' || !hash_equals(coupon_code(), $code)) return 'We don\'t know this coupon code. Check it, or leave it empty.';
    $email = strtolower(trim($email));
    $digits = substr(preg_replace('/\D/', '', $phone), -10);
    $plain = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '(', ''), ')', ''), '.', '')";
    $before = row("SELECT id FROM bookings WHERE status IN ('confirmed', 'completed') AND (email = ?" . (strlen($digits) === 10 ? " OR $plain LIKE ?" : '') . ') LIMIT 1',
        array_merge([$email], strlen($digits) === 10 ? ['%' . $digits] : []));
    return $before ? '' : 'This code is for your next order after your first booking with us. Booked before? Use the same email address, or leave the code empty.';
}

/* Lines with a discount among them, as positive amounts: the discount spread over the rest. */
function net_lines(array $lines): array
{
    $plus = array_values(array_filter($lines, fn($l) => (int) $l[1] > 0));
    $off = -array_sum(array_map(fn($l) => min(0, (int) $l[1]), $lines));
    $sum = array_sum(array_map(fn($l) => (int) $l[1], $plus));
    if ($off <= 0 || $sum <= 0) return $plus;
    $left = max(0, $sum - $off);
    foreach ($plus as $i => $l) {
        $mine = $i === count($plus) - 1 ? $left : (int) round((int) $l[1] * max(0, $sum - $off) / $sum);
        $plus[$i][1] = min($left, $mine);
        $left -= $plus[$i][1];
    }
    return $plus;
}

/* ---------- the price, for the checkout page ---------- */
function price_lines_of(array $priced): array
{
    $lines = [];
    foreach ($priced['items'] as $it) $lines[] = [$it['label'], $it['cents'] === null ? null : (int) $it['cents'], ($it['kind'] ?? '') === 'monthly' ? MONTHLY_SAYS : null];
    if ($priced['travel'] > 0) $lines[] = [travel_label($priced), $priced['travel']];
    return $lines;
}

function address_of(array $in): array
{
    return [
        'street' => clean($in['street'] ?? '', 200),
        'city' => clean($in['city'] ?? '', 120),
        'state' => strtoupper(clean($in['state'] ?? '', 40)),
        'zip' => clean($in['zip'] ?? '', 10),
    ];
}

/* What a set of choices costs, with tax: the numbers the page shows and then charges. */
function checkout_quote(array $in): array
{
    $priced = price_choices($in);
    $web = is_web($priced['service']);
    $lines = price_lines_of($priced);
    $tax = $priced['total'] === null ? null : tax_for(array_map(fn($l) => [$l[0], (int) $l[1]], $lines), address_of($in), $web);
    $total = $priced['total'] === null ? null : $priced['total'] + (int) ($tax['cents'] ?? 0);
    return [
        'lines' => array_map(fn($l) => ['label' => $l[0], 'cents' => $l[1]] + (isset($l[2]) ? ['say' => $l[2]] : []), $lines),
        'tax' => $tax ? $tax['cents'] : null,
        'total' => $total,
        'deposit' => $total !== null && deposit_percent($web) > 0 ? deposit_of($total, $web) : null,
        'deposit_percent' => deposit_percent($web),
        'coupon' => $priced['coupon'], // when a code was sent: what it takes off, or why it can't be used
        // what the customer reads and signs before paying, with this order's details filled in
        'agreement' => agreement_for_quote($in, $priced, $total),
    ];
}

/* ---------- bank and wire transfers ---------- */
/* Where the customer sends the money: an account Stripe opens for this customer (Stripe
   then matches the transfer by itself), or the business's own account from Settings. */
function start_transfer(array $b): array
{
    $amount = booking_due_now($b);
    if ($amount <= 0) throw new RuntimeException('Nothing is due.');
    if (transfer_by_stripe()) {
        try {
            $customer = $b['stripe_customer_id'] ?: stripe('POST', 'customers', [
                'name' => $b['company'] ?: $b['name'], 'email' => $b['email'], 'metadata' => ['booking_ref' => $b['ref']],
            ], 'customer-' . $b['ref'])['id'];
            $pi = stripe('POST', 'payment_intents', [
                'amount' => $amount,
                'currency' => 'usd',
                'customer' => $customer,
                'payment_method_types' => ['customer_balance'],
                'payment_method_data' => ['type' => 'customer_balance'],
                'payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'us_bank_transfer']]],
                'confirm' => 'true',
                'description' => stripe_description($b),
                'metadata' => ['booking_ref' => $b['ref']],
            ], 'transfer-' . $b['ref'] . '-' . $amount);
            $d = $pi['next_action']['display_bank_transfer_instructions'] ?? null;
            if (!$d) throw new RuntimeException('Stripe sent no transfer details.');
            $accounts = [];
            foreach ($d['financial_addresses'] ?? [] as $fa) {
                $a = $fa['aba'] ?? null;
                if (!$a) continue; // US transfers only
                $nets = $fa['supported_networks'] ?? ['ach', 'domestic_wire_us'];
                $accounts[] = [
                    'title' => in_array('ach', $nets, true) ? (in_array('domestic_wire_us', $nets, true) ? 'US bank transfer (ACH) or wire' : 'US bank transfer (ACH)') : 'Domestic wire',
                    'rows' => array_values(array_filter([
                        ['Bank', $a['bank_name'] ?? ''], ['Account holder', $a['account_holder_name'] ?? ''],
                        ['Routing number', $a['routing_number'] ?? ''], ['Account number', $a['account_number'] ?? ''],
                    ], fn($r) => $r[1] !== '')),
                ];
            }
            if (!$accounts) throw new RuntimeException('Stripe sent no US account for the transfer.');
            return ['via' => 'stripe', 'pi' => $pi['id'], 'customer' => $customer, 'amount' => $amount, 'reference' => (string) ($d['reference'] ?? $b['ref']),
                'accounts' => $accounts, 'more' => (string) ($d['hosted_instructions_url'] ?? '')];
        } catch (Throwable $e) {
            if (!own_bank_rows()) throw $e;
            error_log('Stripe transfer failed, using the business\'s own account: ' . $e->getMessage());
        }
    }
    $rows = own_bank_rows();
    if (!$rows) throw new RuntimeException('No bank details are set.');
    return ['via' => 'own', 'amount' => $amount, 'reference' => $b['ref'], 'accounts' => [['title' => 'US bank transfer (ACH) or wire', 'rows' => $rows]], 'more' => ''];
}

/* Saves the transfer details on the booking and waits for the money. */
function await_transfer(array $b): array
{
    $info = start_transfer($b);
    update('bookings', (int) $b['id'], [
        'transfer_info' => json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'stripe_session_id' => $info['pi'] ?? null,
        'stripe_customer_id' => $info['customer'] ?? $b['stripe_customer_id'],
        'payment_status' => 'awaiting_transfer',
        'hold_until' => null,
        'pay_by' => now_local()->modify('+' . transfer_days() . ' weekdays')->format('Y-m-d'),
        'updated_at' => now_utc(),
    ]);
    log_event((int) $b['id'], 'transfer', 'Waiting for a bank or wire transfer of ' . money((int) $info['amount'], true) . ', reference ' . $info['reference'] . '.');
    return booking_by_id((int) $b['id']);
}

function transfer_of(array $b): ?array
{
    $info = json_decode((string) ($b['transfer_info'] ?? ''), true);
    return is_array($info) && !empty($info['accounts']) ? $info : null;
}

/* ---------- what a payment does to a booking ---------- */
/* The customer typed a bank account and Stripe is sending it 1 cent with a code. Nothing is
   taken until they enter that code, so the order isn't booked yet: its time is held as long as
   Stripe waits for the code, and never longer than until the session starts. */
function mark_verifying(array $b, array $pi): array
{
    $id = (int) $b['id'];
    $b = booking_by_id($id) ?? $b;
    $pid = (string) $pi['id'];
    if ($b['status'] !== 'pending' || in_array($b['payment_status'], ['processing', 'paid', 'deposit_paid', 'refunded', 'disputed'], true)) return $b;
    if ($pid !== (string) $b['stripe_session_id']) return $b; // replaced by another payment meanwhile
    if ($b['payment_status'] === 'verifying' && bank_checked($b) === $pid) return $b;
    $step = $pi['next_action']['verify_with_microdeposits'] ?? [];
    $url = (string) ($step['hosted_verification_url'] ?? '');
    $until = min(time() + BANK_CHECK_DAYS * 86400, booking_starts($b)->getTimestamp());
    update('bookings', $id, [
        'payment_status' => 'verifying',
        'transfer_info' => json_encode(['check' => ['pi' => $pid, 'url' => preg_match('#^https://([a-z0-9-]+\.)*stripe\.com/#', $url) ? $url : '']], JSON_UNESCAPED_SLASHES),
        'hold_until' => gmdate('Y-m-d H:i:s', max($until, time() + 60)),
        'updated_at' => now_utc(),
    ]);
    $b = booking_by_id($id);
    log_event($id, 'checkout', 'Bank account given for ' . money(booking_due_now($b), true) . '. Stripe sends it 1 cent with a code, which takes 1 to 2 business days, and emails the customer a link to enter it. '
        . (has_day($b) ? 'The time is held until then, but not booked yet.' : 'It isn\'t booked until then.'));
    crm_sync($id);
    return booking_by_id($id);
}

/* The payment that was last checked with a 1 cent deposit, or ''. */
function bank_checked(array $b): string
{
    return (string) (json_decode((string) ($b['transfer_info'] ?? ''), true)['check']['pi'] ?? '');
}

/* That check while it's still open: where the customer enters the code. */
function bank_check_of(array $b): ?array
{
    if ($b['payment_status'] !== 'verifying') return null;
    return ['url' => (string) (json_decode((string) ($b['transfer_info'] ?? ''), true)['check']['url'] ?? '')];
}

/* A bank account payment was started and the bank is working on it (ACH). The booking is
   confirmed, but nothing counts as paid until the money arrives. */
function mark_processing(array $b, string $reference): array
{
    $id = (int) $b['id'];
    $b = booking_by_id($id) ?? $b;
    if (in_array($b['payment_status'], ['processing', 'paid', 'refunded', 'disputed'], true)) return $b;
    if ($reference !== '' && row('SELECT id FROM payments WHERE booking_id = ? AND reference = ?', [$id, $reference])) return $b; // it already arrived
    $first = $b['status'] === 'pending';
    update('bookings', $id, ['payment_status' => 'processing', 'status' => $first ? 'confirmed' : $b['status'], 'hold_until' => null, 'updated_at' => now_utc()]);
    log_event($id, 'processing', 'A bank payment of ' . money(booking_due_now($b), true) . ' was started' . ($b['payment_method'] === 'paypal' ? ' in PayPal, which is still checking it.' : '. Banks take up to 4 business days.'));
    $b = booking_by_id($id);
    if ($first) notify_booking($b);
    sms_payment($b, 'processing:' . $id . ':' . $reference);
    crm_sync($id);
    return booking_by_id($id);
}

/* A payment that didn't go through. $bank: it was a bank payment that failed days after
   booking, so the customer is emailed a link to pay again. */
function mark_failed(array $b, string $reference, string $why, string $event_key, bool $bank): array
{
    $id = (int) $b['id'];
    $b = booking_by_id($id) ?? $b;
    if ($b['payment_status'] === 'paid' || ($reference !== '' && row('SELECT id FROM payments WHERE booking_id = ? AND reference = ?', [$id, $reference]))) return $b;
    if ($b['status'] !== 'cancelled') update('bookings', $id, ['payment_status' => 'failed', 'updated_at' => now_utc()]);
    log_event($id, 'payment_failed', ($bank ? 'The bank payment didn\'t go through' : 'A payment didn\'t go through') . ($why !== '' ? ': ' . $why : '.'));
    $b = booking_by_id($id);
    if ($b['status'] !== 'cancelled') {
        // a bank payment: right away. A card: only if they don't manage on the page meanwhile
        $refs = ['booking' => $b, 'trigger' => $bank ? 'A bank payment failed' : 'A card was declined'];
        if ($bank) auto_now('payment_failed', 'payment:' . ($reference ?: $event_key), $refs, fn() => send_payment_failed_email($b, $why));
        elseif (auto_on('payment_failed')) run_add('payment_failed', 'card:' . $id, $refs, ['due_at' => gmdate('Y-m-d H:i:s', time() + 600), 'detail' => mb_substr($why, 0, 400) ?: null]);
    }
    notify_booking_alert('payment_problem', $event_key, $b, ($bank ? 'Bank payment failed: ' : 'Payment declined: ') . $b['ref'] . ', ' . $b['name'],
        $bank ? 'A bank payment failed' : 'A payment was declined',
        [$bank ? 'The bank payment for booking ' . h($b['ref']) . ' failed. The customer gets a link to pay again. ' . kind_word($b, 'Don\'t deliver the media', 'Don\'t go on with the website') . ' until it\'s paid.'
            : 'A payment for booking ' . h($b['ref']) . ' was declined. The customer can try again on the booking page.'],
        $why !== '' ? ['Reason' => $why] : []);
    crm_sync($id);
    return booking_by_id($id);
}

/* Money given back. $reference names the refund, so each one is saved once. */
function mark_refunded(array $b, string $reference, int $back, string $how, string $event_key): void
{
    $id = (int) $b['id'];
    if ($back <= 0 || record_payment($b, -$back, $how, $reference) === null) return;
    $full = paid_so_far($b) <= 0;
    if ($full) {
        update('bookings', $id, ['payment_status' => 'refunded', 'updated_at' => now_utc()]);
        tax_reverse($b);
    }
    log_event($id, 'refund', ($full ? 'Refunded in full: ' : 'Partly refunded: ') . money($back, true) . ' (' . $how . ').');
    notify_booking_alert('payment_problem', $event_key, $b, ($full ? 'Refunded: ' : 'Part refund: ') . money($back, true) . ' for ' . $b['ref'] . ', ' . $b['name'],
        $full ? 'A payment was refunded in full' : 'A payment was partly refunded', [h(money($back, true)) . ' was refunded for booking ' . h($b['ref']) . '.']);
    crm_sync($id);
}

/* What was already saved as refunded of one charge or capture. */
function refunded_of(array $b, string $charge): int
{
    return -(int) (row('SELECT SUM(amount_cents) AS s FROM payments WHERE booking_id = ? AND reference LIKE ?', [(int) $b['id'], 'refund:' . $charge . ':%'])['s'] ?? 0);
}

/* The customer's bank or PayPal questions a payment (a dispute or chargeback).
   $state: open, won or lost. */
function mark_disputed(array $b, string $state, int $amount, string $reason, string $dispute_id, string $where, string $answer_by, string $event_key): void
{
    $id = (int) $b['id'];
    $rows = ['Amount' => money($amount, true)] + ($reason !== '' ? ['Reason' => ucfirst(str_replace('_', ' ', strtolower($reason)))] : []);
    if ($state === 'open') {
        update('bookings', $id, ['payment_status' => 'disputed', 'updated_at' => now_utc()]);
        log_event($id, 'attention', 'Payment disputed: ' . money($amount, true) . ($answer_by !== '' ? '. Answer in ' . $where . ' by ' . $answer_by : '') . '.');
        notify_booking_alert('payment_problem', $event_key, $b, 'Payment disputed: ' . money($amount, true) . ', ' . $b['ref'] . ', ' . $b['name'], 'A customer disputed a payment',
            ['The customer\'s bank questioned the payment for booking ' . h($b['ref']) . '. Answer it in ' . h($where) . ($answer_by !== '' ? ' by ' . h($answer_by) : '') . ', or the money goes back to them. ' . kind_word($b, 'Don\'t deliver the media', 'Don\'t go on with the website') . ' until it\'s settled.'],
            $rows + ($answer_by !== '' ? ['Answer by' => $answer_by] : []));
        crm_sync($id);
        return;
    }
    if ($state === 'won') {
        $b = booking_by_id($id) ?? $b;
        if ($b['payment_status'] === 'disputed') update('bookings', $id, ['payment_status' => settled_status($b), 'updated_at' => now_utc()]);
        log_event($id, 'dispute', 'The dispute was closed in your favor: ' . money($amount, true) . '.');
    } else {
        if (record_payment($b, -$amount, 'dispute lost, ' . $where, 'dispute:' . $dispute_id) === null) return;
        $none = paid_so_far($b) <= 0;
        update('bookings', $id, ['payment_status' => $none ? 'refunded' : 'disputed', 'updated_at' => now_utc()]);
        if ($none) tax_reverse($b);
        log_event($id, 'attention', 'The dispute was lost: ' . money($amount, true) . ' went back to the customer.');
    }
    notify_booking_alert('payment_problem', $event_key, $b, 'Dispute ' . $state . ': ' . money($amount, true) . ', ' . $b['ref'] . ', ' . $b['name'], 'A payment dispute was ' . $state,
        [$state === 'won' ? 'You keep the money for booking ' . h($b['ref']) . '.' : 'The money for booking ' . h($b['ref']) . ' went back to the customer.'], $rows);
    crm_sync($id);
}

/* The booking a Stripe or PayPal payment belongs to. */
function booking_for_payment(string $payment_id): ?array
{
    if ($payment_id === '') return null;
    $p = row('SELECT booking_id FROM payments WHERE reference = ?', [$payment_id]);
    if ($p) return booking_by_id((int) $p['booking_id']);
    return row('SELECT * FROM bookings WHERE stripe_session_id = ?', [$payment_id]);
}

/* ---------- Net 30 ---------- */
/* The owner's answer to a customer who asked to pay within 30 days. Either way the
   invoice goes out: due in 30 days, or on the usual terms. */
function decide_net30(array $b, bool $approve, string $by): array
{
    if (($b['terms_status'] ?? '') !== 'requested') throw new InvalidArgumentException('This booking isn\'t waiting for a Net 30 answer.');
    if ($b['total_cents'] === null) throw new InvalidArgumentException('Set every amount in the price first, then answer the Net 30 request.');
    if ($b['status'] === 'cancelled') throw new InvalidArgumentException('This booking was cancelled.');
    update('bookings', (int) $b['id'], ['terms_status' => $approve ? 'approved' : 'declined', 'terms' => $approve ? 'net30' : 'standard', 'updated_at' => now_utc()]);
    log_event((int) $b['id'], 'terms', $by . ($approve ? ' approved Net 30.' : ' declined Net 30.'));
    return issue_invoice(booking_by_id((int) $b['id']), $by);
}
