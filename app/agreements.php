<?php
/* The Media Services Agreement, signed electronically through SignWell
   (https://developers.signwell.com). For each paid order (and pay later orders, when the
   owner chose so) the agreement is filled in with the order's details and sent: the
   customer signs first, then the business. SignWell emails both, keeps the audit trail
   and gives back the signed PDF, which is stored in the database, privately, with the
   order.

   An agreement counts as signed only when SignWell says everyone has signed. Its webhook
   signature covers just the kind of event and its time, so nothing else in a webhook is
   believed: each one only makes us ask SignWell for the document's real status.

   Settings: SIGNWELL_API_KEY in the hosting environment. The webhook is added with one
   button on the Settings page (or SIGNWELL_WEBHOOK_ID in the environment). Until the key
   and the business's signer are there, agreements wait and go out later by themselves. */
defined('CDI') || exit;

const SIGNWELL_API = 'https://www.signwell.com/api/v1/';
const AGREEMENT_SLUG = 'media-services-agreement';
const AGREEMENT_FILE = __DIR__ . '/docs/Media-Services-Agreement.pdf'; // version 20, December 2026
const AGREEMENT_SHA = '16c3f01d2331d3ea0b317090b5b9b4c52595e557e4aac1687360cb5d1a689b7c'; // its blanks are known to agreement_fill()
const AGREEMENT_OPEN = ['sending', 'sent', 'viewed', 'client_signed'];

/* status => what the dashboard calls it, and what it means */
const AGREEMENT_LABELS = [
    'none' => ['Not sent', ''],
    'sending' => ['Not sent', 'It\'s being sent.'],
    'sent' => ['Sent', 'The customer hasn\'t opened it yet.'],
    'viewed' => ['Awaiting signature', 'The customer opened it.'],
    'client_signed' => ['Awaiting signature', 'The customer signed. Now it\'s your turn: SignWell emailed you the link.'],
    'signed' => ['Signed', 'Signed by the customer and by you.'],
    'expired' => ['Expired', 'It wasn\'t signed in time.'],
    'declined' => ['Failed', 'The customer declined to sign.'],
    'failed' => ['Failed', ''],
    'cancelled' => ['Cancelled', ''],
];

/* SignWell answered, and said no: nothing was made there, so it's safe to try again. */
final class SignwellRefused extends RuntimeException {}

/* ---------- SignWell ---------- */
function signwell_on(): bool { return (string) cfg('SIGNWELL_API_KEY', '') !== ''; }

/* Test documents are free and not legally binding. On until the owner switches it off. */
function signwell_test(): bool { return (string) setting_now('signwell_live', '0') !== '1'; }

function signwell_base(): string { return local_test_api('SIGNWELL_API_BASE') ?? SIGNWELL_API; }

function signwell(string $method, string $path, ?array $body = null): array
{
    if (!signwell_on()) throw new SignwellRefused('SignWell isn\'t connected yet.');
    $r = http_json($method, signwell_base() . ltrim($path, '/'), ['X-Api-Key: ' . cfg('SIGNWELL_API_KEY'), 'Content-Type: application/json', 'Accept: application/json'],
        $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES), 'SignWell');
    if ($r['status'] < 400) return $r['data'];
    $d = $r['data'];
    $why = is_string($d['message'] ?? null) ? $d['message'] : (is_string($d['error'] ?? null) ? $d['error'] : '');
    if ($why === '' && !empty($d['errors'])) $why = json_encode($d['errors'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($r['status'] === 401) $why = 'the API key isn\'t right';
    $text = 'SignWell: ' . ($why !== '' ? mb_substr($why, 0, 300) : 'HTTP ' . $r['status']);
    if ($r['status'] < 500) throw new SignwellRefused($text, $r['status']);
    throw new RuntimeException($text, $r['status']);
}

function signwell_hook_url(): string { return app_url('api/signwell-webhook.php'); }

/* The webhook's id, which SignWell also uses as the key that signs its messages. */
function signwell_hook_id(): string { return (string) (cfg('SIGNWELL_WEBHOOK_ID', '') ?: setting_now('signwell_hook')); }

/* Adds our webhook to SignWell, or finds the one already there. */
function signwell_connect(): void
{
    $url = signwell_hook_url();
    foreach (signwell('GET', 'hooks') as $h) if (($h['callback_url'] ?? '') === $url && !empty($h['id'])) { save_setting('signwell_hook', (string) $h['id']); return; }
    $h = signwell('POST', 'hooks', ['callback_url' => $url]);
    if (empty($h['id'])) throw new RuntimeException('SignWell didn\'t return the webhook\'s id.');
    save_setting('signwell_hook', (string) $h['id']);
}

function signwell_event_genuine(array $event): bool
{
    $id = signwell_hook_id();
    $e = $event['event'] ?? [];
    if ($id === '' || !is_string($e['hash'] ?? null) || !isset($e['type'], $e['time'])) return false;
    return hash_equals(hash_hmac('sha256', $e['type'] . '@' . $e['time'], $id), strtolower($e['hash']));
}

/* ---------- when ---------- */
/* What still has to be set up before an agreement can go out, or ''. */
function agreement_problem(): string
{
    if (!signwell_on()) return 'SignWell isn\'t connected yet.';
    if (trim((string) setting_now('signer_name')) === '' || !valid_email((string) setting_now('signer_email'))) return 'The name and email of the person who signs for you are missing in Settings.';
    return '';
}

/* Should this order have an agreement by now? After its payment arrived; an order that is
   paid later follows the owner's choice. A bank payment still on its way waits. */
function agreement_wanted(array $b): bool
{
    if ($b['status'] !== 'confirmed' || (int) $b['total_cents'] <= 0 || !since_crm($b['created_at'])) return false;
    if (booking_starts($b)->getTimestamp() <= time()) return false;
    if (in_array($b['payment_status'], ['paid', 'deposit_paid'], true)) return true;
    return is_pay_after($b) && in_array($b['payment_status'], ['unpaid', 'pending', 'overdue', 'failed'], true) && setting('agreement_paylater', 'booking') === 'booking';
}

function agreement_of(array $b): ?array
{
    return row('SELECT id, booking_id, status, provider_id, test, file_name, client_name, client_email, signer_name, signer_email, sign_url, slot, sent_at, viewed_at, client_signed_at, signed_at, expires_on, error, signed_size, checked_at, created_at, updated_at
                FROM agreements WHERE booking_id = ? ORDER BY id DESC LIMIT 1', [(int) $b['id']]);
}

/* [status, label, what it means] for an order, whether or not it has an agreement. */
function agreement_state(array $b, ?array $a = null): array
{
    $a = $a ?? agreement_of($b);
    if ($a) {
        [$label, $say] = AGREEMENT_LABELS[$a['status']] ?? [ucfirst($a['status']), ''];
        if ($a['error'] && in_array($a['status'], ['failed', 'declined', 'cancelled'], true)) $say = trim($say . ' ' . $a['error']);
        if ((int) $a['test'] === 1) { $label .= ' (test)'; $say = trim($say . ' This is a test document: it isn\'t legally binding.'); }
        return [$a['status'], $label, $say];
    }
    if ($b['status'] === 'cancelled') return ['none', 'Not sent', 'The booking was cancelled.'];
    if (!since_crm($b['created_at'])) return ['none', 'Not sent', 'This order is from before agreements were sent by themselves. You can send one here.'];
    $r = run_find('agreement_send', 'booking:' . $b['id']);
    if ($r && $r['status'] === 'pending') return ['none', 'Not sent', $r['detail'] ?: 'It goes out in a moment.'];
    if (agreement_wanted($b)) return ['none', 'Not sent', agreement_problem() ?: 'It goes out within a few minutes.'];
    return ['none', 'Not sent', $b['status'] === 'confirmed' || $b['status'] === 'pending' ? 'It goes out when the order is paid.' : ''];
}

/* Part of crm_sync(): plans the agreement, and takes back an open one when the booking is
   cancelled. */
function plan_agreement(array $b): void
{
    $a = agreement_of($b);
    if ($a && $b['status'] === 'cancelled' && in_array($a['status'], ['sent', 'viewed', 'client_signed'], true)) agreement_cancel($a, 'The booking was cancelled.');
    $r = run_find('agreement_send', 'booking:' . $b['id']);
    $want = !$a && agreement_wanted($b) ? [['agreement_send', 'booking:' . $b['id'], $r['due_at'] ?? now_utc(), null]] : [];
    runs_plan($b, ['agreement_send'], $want, $a ? 'it was already sent.' : 'the order was cancelled, refunded or finished.');
}

/* ---------- the PDF ---------- */
/* The agreement for this order: the one set for its service on the Documents page. */
function agreement_document(array $b): array
{
    $d = documents_for('agreement', $b)[0] ?? null;
    if (!$d) throw new RuntimeException('No document is marked as an agreement on the Documents page.');
    if ((int) $d['size_bytes'] === 0) {
        $data = $d['slug'] === AGREEMENT_SLUG ? (string) @file_get_contents(AGREEMENT_FILE) : '';
        if ($data === '') throw new RuntimeException('"' . $d['title'] . '" has no file on the Documents page.');
        return ['title' => $d['title'], 'data' => $data];
    }
    if ($d['mime'] !== 'application/pdf') throw new RuntimeException('"' . $d['title'] . '" must be a PDF to be sent for signature.');
    return ['title' => $d['title'], 'data' => (string) base64_decode((string) row('SELECT data FROM documents WHERE id = ?', [(int) $d['id']])['data'], true)];
}

/* What goes in the blanks. */
function agreement_facts(array $b): array
{
    $items = array_column(json_decode((string) $b['items'], true) ?: [], 'label');
    $services = $b['service_name'] . ': ' . implode('; ', $items ?: [$b['service_name']]);
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $b['day'], business_tz());
    return [
        'today' => now_local()->format('m/d/Y'),
        'client' => $b['name'] . ($b['company'] ? ', ' . $b['company'] : ''),
        'services' => $services,
        'place' => booking_address($b),
        'day' => $day->format('m/d/Y'),
        'time' => nice_time($b['start_time']),
        'amount' => money((int) $b['total_cents'], true),
    ];
}

/* Writes the order's details on the lines of version 20 of the agreement. The original
   pages stay as they are: the words are added on top, the way PDF calls an incremental
   update, and the empty form fields are taken out, because SignWell puts its own there. */
function agreement_fill(string $pdf, array $b): string
{
    $f = agreement_facts($b);
    $m = new Pdf(); // measures text
    $out = '';
    $put = function (float $x, float $y, string $s, float $size) use (&$out): void {
        $out .= sprintf("BT 0 0 0 rg /F1 %.2F Tf %.2F %.2F Td (%s) Tj ET\n", $size, $x, $y, Pdf::escape($s));
    };
    $fit = function (string $s, float $width, float $size = 10.5, float $min = 7) use ($m): float {
        while ($size > $min && $m->width($s, $size) > $width) $size -= 0.25;
        return $size;
    };
    $lines = function (string $s, array $widths, float $size) use ($m): array {
        $rows = [''];
        foreach (preg_split('/\s+/u', trim($s)) as $w) {
            $i = count($rows) - 1;
            $try = $rows[$i] === '' ? $w : $rows[$i] . ' ' . $w;
            if ($rows[$i] === '' || $m->width($try, $size) <= $widths[min($i, count($widths) - 1)]) $rows[$i] = $try;
            else $rows[] = $w;
        }
        return $rows;
    };
    $put(231.5, 512.4, $f['today'], $fit($f['today'], 56));
    $put(63, 496.9, $f['client'], $fit($f['client'], 438));
    foreach ([[$f['services'], [488, 488, 488], [[62, 401.2], [62, 375.2], [62, 349.2]]], [$f['place'], [364, 334], [[185, 294.4], [63, 278.9]]]] as [$text, $widths, $at]) {
        $size = 10.5;
        while (count($rows = $lines($text, $widths, $size)) > count($at) && $size > 6.5) $size -= 0.25;
        foreach ($at as $i => [$x, $y]) if (isset($rows[$i])) $put($x, $y, $rows[$i], $size);
    }
    $put(419.5, 278.9, $f['day'], $fit($f['day'], 56));
    $put(492.5, 278.9, $f['time'], $fit($f['time'], 56));
    $put(377, 227.4, $f['amount'], $fit($f['amount'], 56));

    $new = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        8 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> /XObject << /Im1 6 0 R >> >> /Contents [7 0 R 22 0 R] >>',
        12 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> /XObject << /Im1 6 0 R >> >> /Contents 11 0 R >>',
        22 => '<< /Length ' . strlen($out) . " >>\nstream\n" . $out . "\nendstream",
    ];
    if (!preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', $pdf, $x)) throw new RuntimeException('The agreement\'s file can\'t be read.');
    if (!str_ends_with($pdf, "\n")) $pdf .= "\n";
    $table = '';
    foreach ($new as $n => $body) {
        $table .= sprintf("%d 1\n%010d 00000 n \n", $n, strlen($pdf));
        $pdf .= "$n 0 obj\n$body\nendobj\n";
    }
    $start = strlen($pdf);
    return $pdf . "xref\n" . $table . "trailer\n<< /Size 23 /Root 1 0 R /Info 21 0 R /Prev " . $x[1] . " >>\nstartxref\n$start\n%%EOF\n";
}

/* For an agreement we don't know the blanks of (a new version uploaded later): a second
   file with the order's details and the places to sign. */
function agreement_details_page(array $b, string $title): string
{
    $f = agreement_facts($b);
    $pdf = new Pdf();
    $pdf->text(60, 80, 'Order details and signatures', 20, true);
    $pdf->text(60, 104, 'Part of the attached document: ' . $title, 10.5);
    $y = 146;
    foreach (['Agreement date' => $f['today'], 'Client' => $f['client'], 'Order' => $b['ref'], 'Services' => $f['services'], 'Location' => $f['place'],
        'Date and time' => $f['day'] . ' at ' . $f['time'] . ' Eastern Time', 'Total' => $f['amount']] as $label => $value) {
        $pdf->text(60, $y, $label, 10.5, true);
        foreach ($pdf->wrap($value, 372, 10.5) as $line) { $pdf->text(180, $y, $line, 10.5); $y += 15; }
        $y += 7;
    }
    foreach ([[60, (string) setting('business_name')], [318, 'Client']] as [$x, $who]) {
        $pdf->text($x, 520, $who, 11, true);
        foreach (['Name', 'Title', 'Signature', 'Date'] as $i => $label) {
            $pdf->text($x, 564.5 + 26 * $i, $label . ':', 10);
            $pdf->line($x + 58, 570.5 + 26 * $i, $x + 234, 570.5 + 26 * $i, 0.6, [150, 150, 150]);
        }
    }
    return $pdf->output($title);
}

/* The places to sign, in SignWell's units: pixels from the top left, 96 to the inch. */
function agreement_fields(int $page): array
{
    $px = fn(float $pt) => (int) round($pt * 4 / 3);
    $out = [];
    foreach ([['2', 120.0], ['1', 378.0]] as [$who, $x]) {
        foreach ([['autofill_name', 'name'], ['text', 'title'], ['signature', 'signature'], ['date', 'date']] as $i => [$type, $what]) {
            $field = ['api_id' => ($who === '1' ? 'client_' : 'business_') . $what, 'type' => $type, 'recipient_id' => $who, 'page' => $page,
                'x' => $px($x), 'y' => $px(792 - 241.5 + 26 * $i), 'width' => $px(174), 'height' => $px(18), 'required' => true];
            if ($what === 'title') {
                $field['label'] = 'Title';
                if ($who === '1') $field['required'] = false; // a private person has none
                elseif (($t = trim((string) setting_now('signer_title'))) !== '') $field['value'] = $t;
            }
            if ($what === 'date') $field += ['lock_sign_date' => true, 'date_format' => 'MM/DD/YYYY'];
            $out[] = $field;
        }
    }
    return $out;
}

/* ---------- sending ---------- */
/* The automation's work, from a planned run. */
function agreement_send_due(array $b, array $r): array|string|bool
{
    $a = agreement_of($b);
    if ($a) return 'Not needed: it was already sent.';
    if (!agreement_wanted($b)) return 'Not needed: the order was cancelled, refunded or finished.';
    $problem = agreement_problem();
    if ($problem !== '') return ['status' => 'pending', 'detail' => 'Waiting. ' . $problem, 'again' => gmdate('Y-m-d H:i:s', time() + 3600)];
    try {
        $a = agreement_send($b);
    } catch (SignwellRefused $e) {
        if ($e->getCode() === 429) return ['status' => 'pending', 'detail' => 'Waiting. SignWell is busy.', 'again' => gmdate('Y-m-d H:i:s', time() + 300)];
        throw $e;
    }
    return ['status' => 'successful', 'detail' => 'Sent to ' . $a['client_email'] . ((int) $a['test'] ? ', as a test document' : '') . '.'];
}

/* Agreements that waited for the setup go out now. */
function agreements_release(): void
{
    q("UPDATE automation_runs SET due_at = ? WHERE automation = 'agreement_send' AND status = 'pending'", [now_utc()]);
}

/* Sends an agreement for this order. The row is made first, under a lock, so two requests
   can't both send one. */
function agreement_send(array $b, string $by = ''): array
{
    $problem = agreement_problem();
    if ($problem !== '') throw new InvalidArgumentException($problem);
    if ($b['total_cents'] === null) throw new InvalidArgumentException('Set the price first: it\'s written in the agreement.');
    $doc = agreement_document($b);
    $test = signwell_test();
    $days = max(1, min(365, (int) setting('agreement_days', '30')));
    $signer = trim((string) setting_now('signer_name'));
    $signer_email = strtolower(trim((string) setting_now('signer_email')));
    $id = with_lock('agreement', function () use ($b, $doc, $test, $days, $signer, $signer_email) {
        $open = row('SELECT status FROM agreements WHERE booking_id = ? ORDER BY id DESC LIMIT 1', [(int) $b['id']]);
        if ($open && in_array($open['status'], AGREEMENT_OPEN, true)) throw new InvalidArgumentException('This order already has an agreement waiting for signatures.');
        return insert('agreements', [
            'booking_id' => (int) $b['id'], 'status' => 'sending', 'test' => $test ? 1 : 0, 'file_name' => mb_substr($doc['title'], 0, 160), 'file_hash' => hash('sha256', $doc['data']),
            'client_name' => $b['name'], 'client_email' => $b['email'], 'signer_name' => $signer, 'signer_email' => $signer_email, 'slot' => $b['day'] . ' ' . $b['start_time'],
            'expires_on' => now_local()->modify("+$days days")->format('Y-m-d'), 'created_at' => now_utc(), 'updated_at' => now_utc(),
        ]);
    });
    try {
        [$subject, $message] = fill_template_text(email_template('agreement_request'), booking_vars($b));
        $file = fn(string $name, string $data) => ['name' => preg_replace('/[^A-Za-z0-9]+/', '_', $name) . '_' . $b['ref'] . '.pdf', 'file_base64' => base64_encode($data)];
        $known = hash('sha256', $doc['data']) === AGREEMENT_SHA;
        $r = signwell('POST', 'documents', [
            'test_mode' => $test,
            'draft' => false,
            'name' => $doc['title'] . ', ' . $b['ref'],
            'subject' => $subject,
            'message' => $message,
            'files' => $known ? [$file($doc['title'], agreement_fill($doc['data'], $b))] : [$file($doc['title'], $doc['data']), $file('Order_details', agreement_details_page($b, $doc['title']))],
            'fields' => $known ? [agreement_fields(3)] : [[], agreement_fields(1)],
            'recipients' => [['id' => '1', 'name' => $b['name'], 'email' => $b['email']], ['id' => '2', 'name' => $signer, 'email' => $signer_email]],
            'apply_signing_order' => true, // the customer first, then the business
            'reminders' => true,
            'expires_in' => $days,
            'allow_decline' => true,
            'allow_reassign' => false,
            'custom_requester_name' => mb_substr((string) setting('business_name'), 0, 100),
            'custom_requester_email' => (string) setting('email'),
            'redirect_url' => booking_link($b),
            'metadata' => ['booking_ref' => $b['ref']],
        ]);
        if (empty($r['id'])) throw new RuntimeException('SignWell didn\'t return the document\'s id.');
    } catch (Throwable $e) {
        $why = $e->getMessage() . ($e instanceof SignwellRefused ? '' : ' Check in SignWell whether it was sent before you send it again.');
        if ($e instanceof SignwellRefused && $e->getCode() === 429) {
            q('DELETE FROM agreements WHERE id = ?', [$id]); // nothing was made; it's tried again in a few minutes
            throw $e;
        }
        update('agreements', $id, ['status' => 'failed', 'error' => mb_substr($why, 0, 500), 'updated_at' => now_utc()]);
        log_event((int) $b['id'], 'attention', 'The agreement couldn\'t be sent for signature. ' . $why);
        notify_booking_alert('agreement', 'agreement:failed:' . $id, $b, 'Agreement not sent: ' . $b['ref'] . ', ' . $b['name'], 'An agreement couldn\'t be sent',
            ['The agreement for booking ' . h($b['ref']) . ' couldn\'t be sent for signature. Open the order to send it again.'], ['Reason' => $why]);
        throw new RuntimeException($why);
    }
    $url = '';
    foreach ($r['recipients'] ?? [] as $p) if ((string) ($p['id'] ?? '') === '1') $url = (string) ($p['signing_url'] ?? '');
    update('agreements', $id, ['status' => 'sent', 'provider_id' => (string) $r['id'], 'sign_url' => $url !== '' && strlen($url) <= 600 ? $url : null, 'sent_at' => now_utc(), 'checked_at' => now_utc(), 'updated_at' => now_utc()]);
    log_event((int) $b['id'], 'agreement', 'Agreement sent to ' . $b['email'] . ' to sign' . ($test ? ' (test document)' : '') . ($by !== '' ? ', by ' . $by : '') . '.');
    return agreement_of($b);
}

/* Takes an unsigned agreement back, so it can't be signed any more. */
function agreement_cancel(array $a, string $why): void
{
    if (!in_array($a['status'], AGREEMENT_OPEN, true)) return;
    try {
        if ($a['provider_id']) signwell('POST', 'documents/' . rawurlencode($a['provider_id']) . '/cancel', ['reason' => $why]);
    } catch (SignwellRefused $e) {
        if ($e->getCode() === 422) { agreement_check($a); $a = row('SELECT * FROM agreements WHERE id = ?', [(int) $a['id']]); } // it may be signed already
        else error_log('Agreement ' . $a['id'] . ' was not cancelled at SignWell: ' . $e->getMessage());
    }
    if (!in_array($a['status'], AGREEMENT_OPEN, true)) return;
    agreement_set($a, 'cancelled', ['error' => $why]);
    log_event((int) $a['booking_id'], 'agreement', 'The agreement was taken back. ' . $why);
}

/* ---------- its status ---------- */
/* Moves an agreement to a new status, once. False when it was there already. */
function agreement_set(array $a, string $status, array $more = []): bool
{
    $set = ['status' => $status, 'checked_at' => now_utc(), 'updated_at' => now_utc()] + $more;
    $sql = 'UPDATE agreements SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($set))) . " WHERE id = ? AND status <> ? AND status <> 'signed'";
    return q($sql, [...array_values($set), (int) $a['id'], $status])->rowCount() === 1;
}

/* Asks SignWell where the document stands, and does what follows from it. */
function agreement_check(array $a): void
{
    if (!$a['provider_id'] || !signwell_on()) return;
    $id = (int) $a['id'];
    update('agreements', $id, ['checked_at' => now_utc()]);
    if ($a['status'] === 'signed') { agreement_fetch($a); return; }
    if (!in_array($a['status'], AGREEMENT_OPEN, true)) return;
    $d = signwell('GET', 'documents/' . rawurlencode($a['provider_id']));
    if ((string) ($d['id'] ?? '') !== $a['provider_id']) return;
    $b = booking_by_id((int) $a['booking_id']);
    if (!$b) return;
    $done = fn(string $rid): bool => (bool) array_filter($d['recipients'] ?? [], fn($p) => (string) ($p['id'] ?? '') === $rid && preg_match('/^(signed|completed)$/i', (string) ($p['status'] ?? '')));
    $state = strtolower((string) ($d['status'] ?? ''));

    if ($state === 'completed') {
        if (!agreement_set($a, 'signed', ['signed_at' => now_utc(), 'client_signed_at' => $a['client_signed_at'] ?: now_utc(), 'sign_url' => null, 'error' => null])) return;
        log_event((int) $b['id'], 'agreement', 'The agreement is signed by the customer and by you' . ((int) $a['test'] ? ' (test document, not legally binding)' : '') . '.');
        notify_booking_alert('agreement', 'agreement:signed:' . $id, $b, 'Agreement signed: ' . $b['ref'] . ', ' . $b['name'], 'An agreement was signed',
            ['Everyone has signed the agreement for booking ' . h($b['ref']) . '. The signed copy is saved with the order.' . ((int) $a['test'] ? ' This was a test document: it isn\'t legally binding.' : '')]);
        agreement_fetch(row('SELECT * FROM agreements WHERE id = ?', [$id]));
        return;
    }
    $bad = ['declined' => 'declined', 'expired' => 'expired', 'canceled' => 'cancelled', 'cancelled' => 'cancelled', 'bounced' => 'failed', 'blocked' => 'failed', 'error' => 'failed', 'manually completed' => 'failed'][$state] ?? '';
    if ($bad !== '') {
        $why = ['canceled' => 'It was cancelled in SignWell.', 'cancelled' => 'It was cancelled in SignWell.', 'bounced' => 'SignWell\'s email didn\'t reach the customer. Check the address.', 'blocked' => 'SignWell blocked the document.',
            'error' => 'SignWell reported an error.', 'manually completed' => 'It was closed by hand in SignWell without every signature.'][$state] ?? null;
        if (!agreement_set($a, $bad, ['error' => $why, 'sign_url' => null])) return;
        $say = AGREEMENT_LABELS[$bad][1] ?: (string) $why;
        log_event((int) $b['id'], $bad === 'cancelled' ? 'agreement' : 'attention', 'The agreement isn\'t signed. ' . $say);
        if ($bad !== 'cancelled') {
            notify_booking_alert('agreement', 'agreement:' . $bad . ':' . $id, $b, 'Agreement not signed: ' . $b['ref'] . ', ' . $b['name'], 'An agreement wasn\'t signed',
                [h($say) . ' No work can start without it. You can send a new one from the order.']);
        }
        return;
    }
    if ($done('1')) {
        if (agreement_set($a, 'client_signed', ['client_signed_at' => now_utc(), 'sign_url' => null])) log_event((int) $b['id'], 'agreement', 'The customer signed the agreement. It waits for your signature.');
    } elseif ($state === 'viewed' && $a['status'] === 'sent') {
        if (agreement_set($a, 'viewed', ['viewed_at' => now_utc()])) log_event((int) $b['id'], 'agreement', 'The customer opened the agreement.');
    }
}

/* Saves the signed PDF, then sends the customer their copy. SignWell needs a moment to
   seal it, so this can be tried again later. */
function agreement_fetch(array $a): void
{
    if ($a['status'] !== 'signed') return;
    if ((int) $a['signed_size'] === 0) {
        $pdf = http_file(signwell_base() . 'documents/' . rawurlencode($a['provider_id']) . '/completed_pdf', ['X-Api-Key: ' . cfg('SIGNWELL_API_KEY')], 'SignWell');
        if ($pdf === null || !str_starts_with($pdf, '%PDF-')) return;
        q('UPDATE agreements SET signed_pdf = ?, signed_size = ?, signed_hash = ?, updated_at = ? WHERE id = ? AND signed_size = 0', [base64_encode($pdf), strlen($pdf), hash('sha256', $pdf), now_utc(), (int) $a['id']]);
        log_event((int) $a['booking_id'], 'agreement', 'The signed copy of the agreement was saved.');
    }
    $b = booking_by_id((int) $a['booking_id']);
    if ($b) auto_now('agreement_signed', 'agreement:' . $a['id'], ['booking' => $b]);
}

function agreement_pdf_signed(int $id): ?array
{
    $a = row("SELECT * FROM agreements WHERE id = ? AND status = 'signed' AND signed_size > 0", [$id]);
    if (!$a) return null;
    $data = base64_decode((string) $a['signed_pdf'], true);
    $ref = row('SELECT ref FROM bookings WHERE id = ?', [(int) $a['booking_id']])['ref'] ?? $a['id'];
    return $data === false ? null : ['Signed-Agreement-' . $ref . '.pdf', 'application/pdf', $data];
}

function send_signed_agreement(array $b): bool|string
{
    $a = agreement_of($b);
    if (!$a || $a['status'] !== 'signed' || (int) $a['signed_size'] === 0) return 'Not sent: the agreement isn\'t signed.';
    $rows = array_intersect_key(booking_rows($b), array_flip(['Booking', 'Service', 'Date', 'Time', 'Address']));
    $ok = send_template('agreement_signed', ['booking' => $b, 'vars' => booking_vars($b), 'rows' => $rows, 'button' => ['View your booking', booking_link($b)],
        'files' => ['agreement' => (int) $a['id']], 'key' => 'customer:agreement_signed:' . $a['id']]);
    log_event((int) $b['id'], $ok ? 'email' : 'email_failed', ($ok ? 'Signed agreement emailed to ' : 'Could not email the signed agreement to ') . $b['email'] . '.');
    return $ok;
}

/* Part of run_due_jobs(): asks about open agreements every half hour, in case a webhook
   got lost, and closes ones that never got an answer. */
function agreements_poll(): int
{
    foreach (rows("SELECT * FROM agreements WHERE status = 'sending' AND updated_at < ?", [gmdate('Y-m-d H:i:s', time() - 900)]) as $a) {
        agreement_set($a, 'failed', ['error' => 'SignWell gave no answer. Check there whether it was sent before you send it again.']);
    }
    if (!signwell_on()) return 0;
    $n = 0;
    $list = rows("SELECT id FROM agreements WHERE (status IN ('sent', 'viewed', 'client_signed') AND (checked_at IS NULL OR checked_at < ?)) OR (status = 'signed' AND signed_size = 0 AND checked_at < ?) ORDER BY checked_at LIMIT 8",
        [gmdate('Y-m-d H:i:s', time() - 1800), gmdate('Y-m-d H:i:s', time() - 120)]);
    foreach ($list as $x) {
        try { agreement_check(row('SELECT * FROM agreements WHERE id = ?', [(int) $x['id']])); $n++; }
        catch (Throwable $e) { error_log('Agreement ' . $x['id'] . ': ' . $e->getMessage()); }
    }
    return $n;
}
