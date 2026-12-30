<?php
/* Text messages about payments, through Twilio's REST API
   (https://www.twilio.com/docs/messaging/api/message-resource). The customer and the
   business each get one text when a payment arrives, and when a bank payment starts.

   TWILIO_ACCOUNT_SID, TWILIO_AUTH_TOKEN and TWILIO_FROM (environment or app/config.php)
   turn it on. TWILIO_FROM is the company's Twilio number (+1...) or a messaging service
   (MG...). Without them nothing is sent, and the automations' log says so.
   SMS_TRANSPORT=log writes each text to storage/sms instead of sending it (testing).

   A text is an automation run (automations.php): sent once for each payment, after the
   customer's page was answered, kept in the log, and tried again from there. */
defined('CDI') || exit;

const TWILIO_API = 'https://api.twilio.com/2010-04-01/';

function sms_testing(): bool { return (string) cfg('SMS_TRANSPORT', '') === 'log'; }

/* What is still missing before texts can go out, in words, or ''. */
function sms_problem(): string
{
    if (sms_testing()) return '';
    $missing = array_values(array_filter(['TWILIO_ACCOUNT_SID', 'TWILIO_AUTH_TOKEN', 'TWILIO_FROM'], fn($k) => (string) cfg($k, '') === ''));
    if ($missing) return count($missing) === 3 ? 'Text messages aren\'t connected yet.' : 'Text messages still need ' . implode(' and ', $missing) . '.';
    if (!str_starts_with((string) cfg('TWILIO_ACCOUNT_SID', ''), 'AC')) return 'TWILIO_ACCOUNT_SID has to start with AC.';
    if (!preg_match('/^(\+[1-9]\d{7,14}|MG[0-9a-f]{32})$/i', (string) cfg('TWILIO_FROM', ''))) return 'TWILIO_FROM has to be a number like +19045550100, or a messaging service that starts with MG.';
    return '';
}

function sms_ready(): bool { return sms_problem() === ''; }

/* A phone number the way Twilio wants it, or '' when it can't be one. Numbers without a
   country code are US numbers. */
function sms_number(string $phone): string
{
    $digits = preg_replace('/\D/', '', $phone);
    if (str_starts_with(trim($phone), '+')) return preg_match('/^[1-9]\d{7,14}$/', $digits) ? '+' . $digits : '';
    if (strlen($digits) === 11 && $digits[0] === '1') $digits = substr($digits, 1);
    return preg_match('/^[2-9]\d{2}[2-9]\d{6}$/', $digits) ? '+1' . $digits : '';
}

/* "904 674 9984" for a US number, else the number as it is. */
function sms_number_text(string $e164): string
{
    return preg_match('/^\+1(\d{3})(\d{3})(\d{4})$/', $e164, $m) ? "$m[1] $m[2] $m[3]" : $e164;
}

/* Who gets the business's texts: the numbers on the Notifications page, or else the
   business phone. Up to 3. */
function sms_owner_numbers(): array
{
    $out = [];
    foreach (preg_split('/[,;\n]+/', (string) setting('sms_owner', '') ?: (string) setting('phone', '')) as $p) {
        if (($n = sms_number($p)) !== '' && !in_array($n, $out, true)) $out[] = $n;
    }
    return array_slice($out, 0, 3);
}

/* Sends one text and returns Twilio's id for it. Throws with the reason when it can't. */
function sms_send(string $to, string $body): string
{
    if (($why = sms_problem()) !== '') throw new RuntimeException($why);
    if (sms_testing()) {
        $dir = ROOT . '/storage/sms';
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $id = 'log-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        if (file_put_contents($dir . '/' . $id . '.txt', "To: $to\n\n$body\n") === false) throw new RuntimeException('Could not save the text to storage/sms.');
        return $id;
    }
    $from = (string) cfg('TWILIO_FROM');
    $r = twilio('POST', 'Messages.json', ['To' => $to, 'Body' => $body] + (stripos($from, 'MG') === 0 ? ['MessagingServiceSid' => $from] : ['From' => $from]));
    return (string) ($r['sid'] ?? '');
}

function twilio(string $method, string $path, array $params = []): array
{
    $sid = (string) cfg('TWILIO_ACCOUNT_SID', '');
    $url = (local_test_api('TWILIO_API_BASE') ?? TWILIO_API) . 'Accounts/' . rawurlencode($sid) . '/' . $path;
    $r = http_json($method, $url, ['Authorization: Basic ' . base64_encode($sid . ':' . cfg('TWILIO_AUTH_TOKEN', '')), 'Content-Type: application/x-www-form-urlencoded'],
        $method === 'GET' ? null : http_build_query($params, '', '&', PHP_QUERY_RFC1738), 'Twilio');
    if ($r['status'] >= 400) throw new RuntimeException(sms_why((int) ($r['data']['code'] ?? 0), (string) ($r['data']['message'] ?? 'HTTP ' . $r['status'])));
    return $r['data'];
}

/* Twilio's error codes that need something done, in plain words. */
function sms_why(int $code, string $message = ''): string
{
    return [
        20003 => 'Twilio didn\'t accept the account SID and auth token.',
        21211 => 'That isn\'t a phone number Twilio can text.',
        21408 => 'Texts to that country are switched off in Twilio.',
        21606 => 'TWILIO_FROM isn\'t a number of this Twilio account that can text.',
        21608 => 'Twilio\'s trial account only texts numbers that are verified there.',
        21610 => 'They replied STOP, so no more texts go to this number.',
        21614 => 'That number can\'t get texts.',
        30003 => 'The phone is off or can\'t be reached.',
        30005 => 'That number isn\'t in use.',
        30006 => 'That number is a landline, or its network doesn\'t take texts.',
        30007 => 'The phone network blocked the text as spam.',
        30034 => 'The phone networks blocked it: the Twilio number isn\'t registered for business texts (A2P 10DLC) yet.',
    ][$code] ?? 'Twilio: ' . $message . ($code ? ' (' . $code . ')' : '');
}

/* What became of a text a moment after it was sent: [Twilio's word for it, why it failed]. */
function sms_result(string $id): array
{
    if (str_starts_with($id, 'log-')) return ['saved', ''];
    $r = twilio('GET', 'Messages/' . rawurlencode($id) . '.json');
    $bad = in_array($r['status'] ?? '', ['failed', 'undelivered'], true);
    return [(string) ($r['status'] ?? ''), $bad ? sms_why((int) ($r['error_code'] ?? 0), (string) ($r['error_message'] ?? 'not delivered')) : ''];
}

/* ---------- payments ---------- */
/* Plans the two texts about a payment that was just saved. $event is payment:<id>, or
   processing:<booking>:<reference> for a bank payment that was started. $customer: false
   when the owner recorded a payment without telling the customer; $owner: false when the
   owner recorded it. */
function sms_payment(array $b, string $event, bool $customer = true, bool $owner = true): void
{
    try {
        $refs = ['booking' => $b, 'trigger' => str_starts_with($event, 'processing') ? 'A bank payment started' : 'A payment arrived'];
        if ($customer) run_add('sms_payment', $event, $refs);
        if ($owner) run_add('sms_payment_owner', $event, $refs);
        process_due_runs_later();
    } catch (Throwable $e) {
        error_log('Payment texts not planned: ' . $e->getMessage()); // a text never stops a payment
    }
}

/* Does one of them (the automations' handler). A sentence means: not sent, and why. */
function sms_payment_run(array $b, array $r, bool $owner): array|string
{
    if (($why = sms_problem()) !== '') return $why;
    $to = $owner ? sms_owner_numbers() : array_filter([sms_number((string) $b['phone'])]);
    if (!$to) return $owner ? 'No phone number is set for your texts on the Notifications page.' : 'Their phone number can\'t get texts: ' . $b['phone'];
    if (str_starts_with($r['event_key'], 'processing:')) {
        if ($b['payment_status'] !== 'processing') return 'Not needed: the bank payment is already finished.';
        $body = sms_words($b, null, $owner);
    } else {
        $p = row('SELECT * FROM payments WHERE id = ?', [(int) substr($r['event_key'], strlen('payment:'))]);
        if (!$p) return 'That payment was deleted.';
        $body = sms_words($b, $p, $owner);
    }
    $sent = [];
    $failed = [];
    foreach ($to as $n) {
        try { sms_send($n, $body); $sent[] = sms_number_text($n); }
        catch (Throwable $e) { $failed[] = sms_number_text($n) . ': ' . $e->getMessage(); }
    }
    $said = $sent ? (sms_testing() ? 'Saved, not sent' : 'Text sent') . ' to ' . implode(', ', $sent) . '. "' . $body . '"' : '';
    // with several numbers, one that worked is enough: trying again would text it twice
    if (!$sent) return ['status' => 'failed', 'error' => implode(' ', $failed)];
    log_event((int) $b['id'], 'sms', ($owner ? 'Texted you about the payment: ' : 'Texted the customer about the payment: ') . implode(', ', $sent) . '.');
    return ['status' => 'successful', 'detail' => $said . ($failed ? ' Not sent to ' . implode(' ', $failed) : '')];
}

/* The text itself. $p: the payment, or null for a bank payment on its way. */
function sms_words(array $b, ?array $p, bool $owner): string
{
    $inv = current_invoice($b);
    $left = $p && $inv ? invoice_balance($inv) : 0;
    $amount = money($p ? (int) $p['amount_cents'] : booking_due_now($b), true);
    if ($owner) {
        $name = mb_substr(clean_line((string) $b['name'], 60), 0, 40);
        $when = has_day($b) ? ', ' . short_day($b['day']) . ' at ' . nice_time($b['start_time']) : '';
        return ($p ? 'Payment received: ' : 'Bank payment started: ') . $amount . ' from ' . $name . ' for order ' . $b['ref'] . ', ' . $b['service_name'] . $when . '. '
            . ($p ? ($left > 0 ? money($left, true) . ' is still owed.' : 'Paid in full.') : 'It can take up to 4 business days to arrive.');
    }
    $phone = sms_number_text(sms_number((string) setting('phone', '')));
    return setting('business_name', 'Complete Drone Imagery') . ': '
        . ($p ? 'We received your payment of ' . $amount . ' for order ' . $b['ref'] . '. ' . ($left > 0 ? money($left, true) . ' is left to pay. ' : '') . 'Thank you!'
            : 'Your bank payment of ' . $amount . ' for order ' . $b['ref'] . ' is on its way. Banks take up to 4 business days. We text you when it arrives.')
        . ($phone !== '' ? ' Questions? Call ' . $phone . '.' : '') . ' Reply STOP to stop texts.';
}
