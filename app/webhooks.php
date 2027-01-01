<?php
/* What Stripe's and PayPal's events do to bookings. The files in api/ check that an event
   is genuine first. Events can come late, twice or out of order: every payment is saved
   by its id once, and a finished payment isn't undone by an older event. */
defined('CDI') || exit;

const STRIPE_EVENTS = [
    'payment_intent.succeeded', 'payment_intent.processing', 'payment_intent.payment_failed', 'payment_intent.partially_funded',
    'checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed', 'checkout.session.expired',
    'charge.refunded', 'charge.dispute.created', 'charge.dispute.closed',
];
const PAYPAL_EVENTS = [
    'CHECKOUT.ORDER.APPROVED', 'PAYMENT.CAPTURE.COMPLETED', 'PAYMENT.CAPTURE.PENDING', 'PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.DECLINED',
    'PAYMENT.CAPTURE.REFUNDED', 'PAYMENT.CAPTURE.REVERSED', 'CUSTOMER.DISPUTE.CREATED', 'CUSTOMER.DISPUTE.RESOLVED',
];

function stripe_event(array $event): void
{
    $type = (string) ($event['type'] ?? '');
    $obj = $event['data']['object'] ?? [];
    $key = 'stripe:' . $event['id'];
    if (!in_array($type, STRIPE_EVENTS, true)) return;

    $ref = $obj['metadata']['booking_ref'] ?? ($obj['client_reference_id'] ?? null);
    $b = $ref ? row('SELECT * FROM bookings WHERE ref = ?', [$ref]) : null;
    $pi = str_starts_with($type, 'payment_intent.') ? (string) ($obj['id'] ?? '') : (string) ($obj['payment_intent'] ?? '');
    if (!$b) $b = booking_for_payment($pi) ?? row('SELECT * FROM bookings WHERE stripe_session_id = ?', [(string) ($obj['id'] ?? '')]);
    if (!$b) return; // not one of ours

    switch ($type) {
        case 'payment_intent.succeeded':
        case 'payment_intent.processing':
            apply_intent($b, $obj);
            break;
        case 'payment_intent.payment_failed':
            $checked = $b['payment_status'] === 'verifying'; // the 1 cent deposit didn't work out
            $bank = $checked || in_array($b['payment_status'], ['processing', 'awaiting_transfer'], true) || ($obj['last_payment_error']['payment_method']['type'] ?? '') === 'us_bank_account';
            mark_failed($b, $pi, stripe_why($obj['last_payment_error'] ?? []), $key, $checked || ($bank && $b['status'] === 'confirmed'));
            break;
        case 'payment_intent.partially_funded':
            $left = (int) ($obj['next_action']['display_bank_transfer_instructions']['amount_remaining'] ?? 0);
            log_event((int) $b['id'], 'attention', 'Part of the bank transfer arrived.' . ($left ? ' Still missing: ' . money($left, true) . '.' : ''));
            notify_booking_alert('payment_problem', $key, $b, 'Transfer too low: ' . $b['ref'] . ', ' . $b['name'], 'Only part of a transfer arrived',
                ['The customer sent less than was asked for booking ' . h($b['ref']) . '. Stripe keeps it until the rest arrives.' . ($left ? ' Still missing: ' . h(money($left, true)) . '.' : '')]);
            break;
        case 'checkout.session.completed':
        case 'checkout.session.async_payment_succeeded':
            // the payment itself says whether it's paid or still on its way
            if ($pi !== '') apply_intent($b, stripe('GET', 'payment_intents/' . rawurlencode($pi)));
            break;
        case 'checkout.session.async_payment_failed':
            // payment_intent.payment_failed comes as well; whichever is first counts
            if ($b['payment_status'] !== 'failed') mark_failed($b, $pi, '', $key, true);
            break;
        case 'checkout.session.expired':
            if ($b['status'] === 'pending' && in_array($b['payment_method'], ['card', 'ach'], true) && $b['stripe_session_id'] === ($obj['id'] ?? '')
                && in_array($b['payment_status'], ['unpaid', 'pending', 'failed'], true) && (!$b['hold_until'] || $b['hold_until'] < now_utc())) {
                expire_booking($b, 'The customer opened Stripe\'s payment page but didn\'t pay in time, so the booking was cancelled and its time released.');
            }
            break;
        case 'charge.refunded':
            // Stripe gives everything refunded of this payment so far: save what is new
            $charge = (string) ($obj['id'] ?? '');
            $total = (int) ($obj['amount_refunded'] ?? 0);
            mark_refunded($b, 'refund:' . $charge . ':' . $total, $total - refunded_of($b, $charge), 'refund, Stripe', $key);
            break;
        case 'charge.dispute.created':
        case 'charge.dispute.closed':
            $status = (string) ($obj['status'] ?? '');
            $amount = (int) ($obj['amount'] ?? 0);
            if (str_starts_with($status, 'warning')) {
                // a question from the bank, before any money moves
                if ($type === 'charge.dispute.created') {
                    log_event((int) $b['id'], 'attention', 'The customer\'s bank asked about a payment of ' . money($amount, true) . '.');
                    notify_booking_alert('payment_problem', $key, $b, 'Bank question about a payment: ' . $b['ref'] . ', ' . $b['name'], 'A bank asked about a payment',
                        ['The customer\'s bank asked about a payment for booking ' . h($b['ref']) . '. No money moved. See it in your Stripe dashboard.'], ['Amount' => money($amount, true)]);
                }
                break;
            }
            $by = (int) ($obj['evidence_details']['due_by'] ?? 0);
            $state = $type === 'charge.dispute.created' ? 'open' : ($status === 'won' ? 'won' : ($status === 'lost' ? 'lost' : ''));
            if ($state !== '') mark_disputed($b, $state, $amount, (string) ($obj['reason'] ?? ''), (string) ($obj['id'] ?? ''), 'Stripe', $by ? local_day_of(gmdate('Y-m-d H:i:s', $by)) : '', $key);
            break;
    }
}

function paypal_event(array $event): void
{
    $type = (string) ($event['event_type'] ?? '');
    $r = $event['resource'] ?? [];
    $key = 'paypal:' . $event['id'];
    $cents = paypal_cents((string) ($r['amount']['value'] ?? '0'));

    if ($type === 'CUSTOMER.DISPUTE.CREATED' || $type === 'CUSTOMER.DISPUTE.RESOLVED') {
        $b = booking_for_payment((string) ($r['disputed_transactions'][0]['seller_transaction_id'] ?? ''));
        if (!$b) return;
        $won = in_array($r['dispute_outcome']['outcome_code'] ?? '', ['RESOLVED_SELLER_FAVOUR', 'CANCELED_BY_BUYER'], true);
        mark_disputed($b, $type === 'CUSTOMER.DISPUTE.CREATED' ? 'open' : ($won ? 'won' : 'lost'), paypal_cents((string) ($r['dispute_amount']['value'] ?? '0')), (string) ($r['reason'] ?? ''),
            (string) ($r['dispute_id'] ?? $event['id']), 'PayPal', '', $key);
        return;
    }

    // refunds point at the payment they belong to
    $capture = (string) ($r['id'] ?? '');
    if (in_array($type, ['PAYMENT.CAPTURE.REFUNDED', 'PAYMENT.CAPTURE.REVERSED'], true)) {
        foreach ($r['links'] ?? [] as $l) if (($l['rel'] ?? '') === 'up' && preg_match('#/captures/([^/?]+)#', (string) $l['href'], $m)) $capture = $m[1];
    }
    $ref = (string) ($r['custom_id'] ?? ($r['purchase_units'][0]['custom_id'] ?? ''));
    $b = $ref !== '' ? row('SELECT * FROM bookings WHERE ref = ?', [$ref]) : null;
    if (!$b) $b = booking_for_payment($capture);
    if (!$b) return;

    switch ($type) {
        case 'CHECKOUT.ORDER.APPROVED': // approved, but the customer never came back to our page
            if (($r['id'] ?? '') === $b['paypal_order_id']) paypal_capture($b);
            break;
        case 'PAYMENT.CAPTURE.COMPLETED':
        case 'PAYMENT.CAPTURE.PENDING':
            paypal_apply_capture($b, $r);
            break;
        case 'PAYMENT.CAPTURE.DENIED':
        case 'PAYMENT.CAPTURE.DECLINED':
            mark_failed($b, $capture, 'PayPal didn\'t accept the payment.', $key, $b['status'] === 'confirmed');
            break;
        case 'PAYMENT.CAPTURE.REFUNDED':
        case 'PAYMENT.CAPTURE.REVERSED':
            mark_refunded($b, 'refund:' . $capture . ':' . ($r['id'] ?? $event['id']), $cents, 'refund, PayPal', $key);
            break;
    }
}
