<?php
/* The agreement of each order, signed on the website: the Media Services Agreement, or the
   Web Development Agreement for a website.

   The customer reads the document's own pages on the order page, with their order's details
   and the business's name, title, signature and date written on them, and signs there
   before paying: drawn on the screen, or a photo of their signature. Every order is signed
   there, also one whose price is set later: its amount says "To be confirmed". Orders that
   were placed without a signature get a secure link, once the price is final.
   The business's signature from Settings goes on the moment the customer signs, with the
   same date, and the PDF is saved with the order. Once the booking is confirmed, both
   sides get it by email: the customer's copy is in the booking confirmation.

   Every signature is kept with what the blanks said, the exact file, the time, how it was
   made, the internet address and the browser; the PDF's last page lists all of that.

   Statuses: sent (the customer has a link and hasn't signed), client_signed, signed (by
   both), cancelled (taken back). Only a real signature moves one to client_signed, and a
   signed one never changes again: a new signature is a new row. */
defined('CDI') || exit;

require_once __DIR__ . '/signature.php';

/* The agreements whose blanks we know, for each kind of order, with the document about how
   we work that is agreed to next to it. at: where the blanks are, for agreement_marks().
   Their pages are pictures in assets/docs/pages of the website, their text is in order.html. */
const AGREEMENTS = [
    'shoot' => [
        'name' => 'Media Services Agreement', 'slug' => 'media-services-agreement', 'file' => __DIR__ . '/docs/Media-Services-Agreement.pdf', // version 22, January 2027
        'sha' => '2208092fb15acb24e3c5be410d0b0826d694ddeac97115614843f61bcc707cae',
        'before' => ['16c3f01d2331d3ea0b317090b5b9b4c52595e557e4aac1687360cb5d1a689b7c' => __DIR__ . '/docs/Media-Services-Agreement-v20.pdf'], // orders signed on it keep it; the blanks are in the same places
        'at' => ['place' => [[185, 294.4, 364], [63, 278.9, 334]], 'day' => [419.5, 278.9], 'time' => [492.5, 278.9], 'amount' => [377, 227.4]],
        'process' => ['name' => 'Creative Process', 'slug' => 'creative-process', 'file' => __DIR__ . '/docs/Creative-Process.pdf', // version 18
            'sha' => '5f98a9300e89605c2ac94926fe5eeff8659b5fa6d0f3e1a99dbc97dc4c3ca3a1'],
    ],
    'web' => [
        'name' => 'Web Development Agreement', 'slug' => 'web-development-agreement', 'file' => __DIR__ . '/docs/Web-Development-Agreement.pdf', // December 2026
        'sha' => '0841de237c579e8d5467d631ab4303f90eae766dd02c0bc732d551573bf967a7',
        'at' => ['place' => [[150, 294.4, 392], [63, 278.9, 478]], 'amount' => [178.3, 211.9]],
        'process' => ['name' => 'Web Development Process', 'slug' => 'web-development-process', 'file' => __DIR__ . '/docs/Web-Development-Process.pdf',
            'sha' => '0d80ec12380fc9d4a4dba1fe0730097265391fefced959604b1bf7b89e622a98'],
    ],
];

const AMOUNT_OPEN = 'To be confirmed'; // the amount on it while part of the price isn't final
const DATE_OPEN = 'To be agreed'; // the date and time on it for a service that is ordered without them

/* status => label, what it means for the owner */
const AGREEMENT_LABELS = [
    'sent' => ['Waiting for the customer', 'The customer has a secure link to read and sign it.'],
    'client_signed' => ['Signed by the customer', 'Your signature is added in a moment.'],
    'signed' => ['Signed', 'Signed by the customer and by you.'],
    'cancelled' => ['Taken back', 'It can\'t be signed any more.'],
];
const AGREEMENT_COLUMNS = 'id, booking_id, status, provider, file_name, file_hash, client_name, client_title, client_email, signer_name, signer_title, sign_way, sign_ip, sign_agent, facts, slot, sent_at, viewed_at, client_signed_at, signed_at, error, signed_size, signed_hash, created_at, updated_at';

/* The agreement for this kind of order. */
function agreement_kind(array $b): array { return AGREEMENTS[is_web($b) ? 'web' : 'shoot']; }

/* The one a saved signature belongs to, by its file. Null for a file we don't know. */
function agreement_known(?string $sha): ?array
{
    foreach (AGREEMENTS as $k) {
        if ($k['sha'] === $sha) return $k;
        if (isset($k['before'][$sha])) return ['file' => $k['before'][$sha], 'sha' => $sha] + $k;
    }
    return null;
}

/* What a saved agreement is called: our own ones by their name, another by its document's title. */
function agreement_title(array $a): string
{
    return (agreement_known($a['file_hash'] ?? AGREEMENTS['shoot']['sha'])['name'] ?? '') ?: (string) $a['file_name'];
}

/* ---------- when ---------- */
/* What still has to be set up before the business can sign, or ''. */
function agreement_problem(): string
{
    if (trim(setting_now('signer_name')) === '' || trim(setting_now('signer_title')) === '') return 'The name and title of the person who signs for you are missing in Settings.';
    return company_signature() === null ? 'Your signature is missing in Settings.' : '';
}

/* The last agreement of an order, without its pictures and files. */
function agreement_of(array $b): ?array
{
    return row('SELECT ' . AGREEMENT_COLUMNS . ' FROM agreements WHERE booking_id = ? ORDER BY id DESC LIMIT 1', [(int) $b['id']]);
}

/* Does this order still need the customer's signature, and can it be signed now? Orders
   from before signing was on the website only when the owner asked for it. */
function agreement_due(array $b, ?array $a = null): bool
{
    if (!in_array($b['status'], ['pending', 'confirmed'], true) || (int) $b['total_cents'] <= 0) return false;
    $a = $a ?? agreement_of($b);
    if ($a && $a['status'] === 'sent') return true;
    if ($a && $a['status'] !== 'cancelled') return false;
    return !$a && $b['created_at'] >= (string) setting('sign_since', '9') && agreement_document($b) !== null;
}

/* What changed on the order since the customer signed, like "the amount and the date". */
function agreement_changes(array $b, array $a): string
{
    $was = json_decode((string) $a['facts'], true) ?: [];
    $now = agreement_facts($b);
    $out = [];
    foreach (['services' => 'the services', 'place' => kind_word($b, 'the location', 'the address'), 'day' => 'the date', 'time' => 'the time', 'amount' => 'the amount'] as $k => $word) {
        // a first date, for an order signed without one, is what both agreed to add
        if (isset($was[$k]) && $was[$k] !== $now[$k] && $was[$k] !== DATE_OPEN) $out[] = $word;
    }
    return count($out) > 1 ? implode(', ', array_slice($out, 0, -1)) . ' and ' . end($out) : ($out[0] ?? '');
}

/* [status, label, what it means] for an order, whether or not it has an agreement. */
function agreement_state(array $b, ?array $a = null): array
{
    $a = $a ?? agreement_of($b);
    if ($a) {
        [$label, $say] = AGREEMENT_LABELS[$a['status']] ?? [ucfirst(str_replace('_', ' ', $a['status'])), ''];
        if ($a['status'] === 'client_signed') {
            $say = $b['status'] === 'cancelled' ? 'The booking was cancelled, so your signature isn\'t added.' : (agreement_waits($b, $a) ?: $say);
        }
        if ($a['error'] && $a['status'] === 'cancelled') $say = trim($say . ' ' . $a['error']);
        return [$a['status'], $label, $say];
    }
    if ($b['status'] === 'cancelled') return ['none', 'Not signed', 'The booking was cancelled.'];
    if ($b['total_cents'] === null) return ['none', 'Not signed', 'The customer signs it once you set the price: they get a link by email.'];
    if (agreement_due($b)) return ['none', 'Not signed', auto_on('agreement_send') ? 'The customer gets a link to sign it within a few minutes.' : 'The email with the link to sign is switched off on the Automations page.'];
    return ['none', 'Not signed', $b['status'] === 'completed' ? '' : 'This order is from before agreements were signed on the website. You can ask for a signature here.'];
}

/* Why the business's signature isn't added by itself yet, or ''. */
function agreement_waits(array $b, array $a): string
{
    $changed = agreement_changes($b, $a);
    if ($changed !== '') return 'Since the customer signed, ' . $changed . ' changed on the order. Ask for a new signature, or add yours to what they signed.';
    if (!auto_on('agreement_sign')) return 'Adding your signature by itself is switched off on the Automations page.';
    return agreement_problem();
}

/* Part of crm_sync(): asks for a signature that is missing, adds the business's own where
   that couldn't happen at once, and emails the signed copy when the booking is confirmed. */
function plan_agreement(array $b): void
{
    $a = agreement_of($b);
    $event = 'booking:' . $b['id'];
    $first = fn(string $key, string $event) => run_find($key, $event)['due_at'] ?? now_utc();
    $ask = !$a && agreement_due($b) ? [['agreement_send', $event, $first('agreement_send', $event), null]] : [];
    runs_plan($b, ['agreement_send'], $ask, $a ? 'the customer signed or has the link already.' : 'the order was cancelled or finished.');
    $of = 'agreement:' . ($a['id'] ?? 0);
    $sign = $a && $a['status'] === 'client_signed' && $b['status'] !== 'cancelled' ? [['agreement_sign', $of, $first('agreement_sign', $of), null]] : [];
    runs_plan($b, ['agreement_sign'], $sign, 'the booking was cancelled, or the agreement is signed already.');
    $send = $a && $a['status'] === 'signed' && in_array($b['status'], ['confirmed', 'completed'], true) ? [['agreement_signed', $of, $first('agreement_signed', $of), null]] : [];
    runs_plan($b, ['agreement_signed'], $send, 'the booking isn\'t confirmed.');
    if ($send && !auto_on('agreement_signed')) agreement_alert($b, $a); // the business hears of it all the same
}

/* ---------- what is signed ---------- */
/* The agreement for this order, the one set for its service on the Documents page: its
   title, file and address. Null when no document is an agreement. known: is it the version
   whose blanks and text we know? */
function agreement_document(array $b, bool $with_file = false): ?array
{
    $d = documents_for('agreement', $b)[0] ?? null;
    return $d ? signable_document($d, agreement_kind($b), $with_file) : null;
}

/* $k: the version we know, with its slug, file and sha. */
function signable_document(array $d, array $k, bool $with_file = false): array
{
    $path = document_path($d);
    $out = ['title' => $d['title'], 'url' => str_starts_with($path, 'api/') ? app_url($path) : $path, 'known' => $d['slug'] === $k['slug'] && (int) $d['size_bytes'] === 0];
    if ($out['known'] && !$with_file) return $out;
    $data = $out['known'] ? (string) @file_get_contents($k['file'])
        : ((int) $d['size_bytes'] > 0 ? (string) base64_decode((string) row('SELECT data FROM documents WHERE id = ?', [(int) $d['id']])['data'], true) : '');
    $out['known'] = hash('sha256', $data) === $k['sha'];
    if (!$with_file) return $out;
    if (!str_starts_with($data, '%PDF-')) throw new RuntimeException('"' . $d['title'] . '" has no PDF on the Documents page, so it can\'t be signed.');
    return $out + ['data' => $data];
}

/* What goes in the blanks. */
function agreement_facts(array $b): array
{
    $items = array_column(array_filter(json_decode((string) $b['items'], true) ?: [], fn($i) => ($i['kind'] ?? '') !== 'coupon'), 'label'); // a discount is in the amount
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $b['day'], business_tz());
    $open = !has_day($b) && !asks_day($b) ? DATE_OPEN : '';
    return [
        'today' => now_local()->format('m/d/Y'),
        'client' => $b['name'] . ($b['company'] ? ', ' . $b['company'] : ''),
        'services' => $b['service_name'] . ': ' . implode('; ', $items ?: [$b['service_name']]),
        'place' => booking_address($b),
        'day' => $open ?: ($day ? $day->format('m/d/Y') : ''),
        'time' => $open ?: ($b['start_time'] ? nice_time($b['start_time']) : ''),
        'amount' => $b['total_cents'] === null ? AMOUNT_OPEN : money((int) $b['total_cents'], true),
    ];
}

/* Who signs, for an order that isn't signed yet: the customer, with a signature once there
   is one, and the business as it will sign, with today's date. Also while a part of the
   price still has to be confirmed. Nobody before we know who, where and (for a service
   with a date) when: the business's signature is for real orders. */
function agreement_sides(array $b, ?array $sig = null): array
{
    if ($b['total_cents'] !== null && (int) $b['total_cents'] <= 0 || trim((string) $b['name']) === '' || ($b['street'] ?? '') === '' || (!has_day($b) && asks_day($b))) return [];
    $today = now_local()->format('m/d/Y');
    return [
        'business' => agreement_problem() === '' && auto_on('agreement_sign') ? ['name' => trim((string) setting('signer_name')), 'title' => trim((string) setting('signer_title')), 'png' => (string) company_signature(), 'date' => $today] : null,
        'client' => ['name' => $b['name'], 'title' => $sig['title'] ?? '', 'png' => $sig['png'] ?? '', 'date' => $today],
    ];
}

/* What the order page shows to read and sign: both documents, and what is written on the
   agreement's pages. marks: the words, and the business's signature as a picture. Null
   when nothing has to be signed. */
function agreement_page(array $b): ?array
{
    $doc = agreement_document($b);
    if (!$doc) return null;
    $k = agreement_kind($b);
    $process = agreement_process($k);
    $facts = agreement_facts($b);
    $marks = $doc['known'] ? agreement_marks($facts, agreement_sides($b), $k['at']) : null;
    return $doc + [
        'kind' => is_web($b) ? 'web' : 'shoot',
        'facts' => $facts,
        'marks' => $marks ? ['words' => $marks['words'], 'signs' => array_map(fn($s) => ['png' => $s['png'] === '' ? null : signature_src($s['png'])] + $s, $marks['signs'])] : null,
        'process' => $process ? signable_document($process, $k['process']) : null,
    ];
}

/* How we work, shown and agreed to next to the agreement: the Creative Process while it's
   public, or the one for websites while it's switched on. $k: the agreement's kind. */
function agreement_process(array $k): ?array
{
    $d = row('SELECT ' . DOC_COLUMNS . ' FROM documents WHERE slug = ?', [$k['process']['slug']]);
    return $d && ($k === AGREEMENTS['web'] ? (int) $d['active'] === 1 && !document_has($d, 'internal') : document_public($d)) ? $d : null;
}

/* The same for an order that isn't placed yet, from the choices on the page. */
function agreement_for_quote(array $in, array $priced, ?int $total): ?array
{
    return agreement_page(agreement_order($in, $priced, $total));
}

/* An order that isn't placed yet, as far as an agreement needs it. */
function agreement_order(array $in, array $priced, ?int $total): array
{
    $text = fn(string $k, int $max) => clean($in[$k] ?? '', $max);
    $timed = order_timed($priced['service'], $in);
    return address_of($in) + [
        'id' => 2147483647, 'service_id' => (int) $priced['service']['id'], 'service_name' => $priced['service']['name'], 'kind' => $priced['service']['kind'],
        'items' => json_encode($priced['items'], JSON_UNESCAPED_UNICODE), 'name' => $text('name', 160), 'email' => $text('email', 190), 'company' => $text('company', 160),
        'unit' => $text('unit', 60), 'payment_method' => (string) ($in['payment'] ?? ''), 'total_cents' => $total,
        'day' => $timed && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($in['date'] ?? '')) ? $in['date'] : '',
        'start_time' => $timed && preg_match('/^\d{2}:\d{2}$/', (string) ($in['time'] ?? '')) ? $in['time'] : '',
    ];
}

/* The agreement filled in before it's sent, to open as a PDF while signing. A line at the
   foot says so: this copy isn't an order. Null for a document whose blanks we don't know. */
function agreement_draft(array $b, ?array $sig): ?string
{
    $doc = agreement_document($b, true);
    return $doc && $doc['known'] ? agreement_fill($doc['data'], agreement_facts($b), agreement_sides($b, $sig), null, agreement_kind($b)['at'], 'Preview, not submitted yet') : null;
}

/* What that copy is made from is kept for ten minutes (api/agreement-draft.php). */
function agreement_drafts_since(): string { return gmdate('Y-m-d H:i:s', time() - 600); }
function agreement_drafts_clean(): void
{
    q("DELETE FROM private_files WHERE k LIKE 'draft:%' AND updated_at < ?", [agreement_drafts_since()]);
}

/* ---------- signing ---------- */
/* The signature in what the browser sent ({sign: {image, way, title, agree}}), checked.
   agree has a box for each document, {process, agreement}: "I have read and agree to ...".
   They come with every signature, never instead of one; a preview is made before them. */
function signature_from(array $in, bool $agreed = true, bool $web = false): array
{
    $k = AGREEMENTS[$web ? 'web' : 'shoot'];
    $s = $in['sign'] ?? null;
    if (!is_array($s) || !is_string($s['image'] ?? null) || $s['image'] === '') throw new InvalidArgumentException('Please sign the ' . $k['name'] . ' first.');
    $need = agreement_process($k) ? ['process', 'agreement'] : ['agreement'];
    foreach ($agreed ? $need : [] as $doc) {
        if (!is_array($s['agree'] ?? null) || ($s['agree'][$doc] ?? null) !== true) throw new InvalidArgumentException('Tick that you have read and agree to ' . (count($need) > 1 ? 'both documents' : 'the agreement') . ' first.');
    }
    return ['png' => signature_read($s['image']), 'way' => ($s['way'] ?? '') === 'upload' ? 'upload' : 'draw', 'title' => clean_line(is_string($s['title'] ?? null) ? $s['title'] : '', 120),
        'company' => is_string($s['company'] ?? null) ? clean($s['company'], 160) : null, 'agreed' => $agreed ? $need : []];
}

/* Saves the customer's signature on this order's agreement. */
function agreement_client_signs(array $b, array $sig): void
{
    $doc = agreement_document($b, true);
    if (!$doc) return;
    $now = now_utc();
    $set = [
        'status' => 'client_signed', 'provider' => 'website', 'file_name' => mb_substr($doc['title'], 0, 160), 'file_hash' => hash('sha256', $doc['data']),
        'file_pdf' => $doc['known'] ? null : base64_encode($doc['data']), // ours is always here; another one could be replaced later
        'client_name' => $b['name'], 'client_title' => $sig['title'] ?: null, 'client_email' => $b['email'], 'client_sign' => base64_encode($sig['png']), 'sign_way' => $sig['way'],
        'sign_ip' => client_ip(), 'sign_agent' => clean_line($_SERVER['HTTP_USER_AGENT'] ?? '', 300), 'facts' => json_encode(agreement_facts($b) + ['agreed' => $sig['agreed']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'slot' => $b['day'] . ' ' . $b['start_time'], 'client_signed_at' => $now, 'error' => null, 'updated_at' => $now,
    ];
    $open = agreement_of($b);
    if ($open && $open['status'] === 'sent') update('agreements', (int) $open['id'], $set);
    else insert('agreements', $set + ['booking_id' => (int) $b['id'], 'created_at' => $now]);
    log_event((int) $b['id'], 'agreement', $b['name'] . ' signed the ' . $doc['title'] . ' on the website (' . ($sig['way'] === 'upload' ? 'a photo of the signature' : 'drawn on the screen') . ').');
    // the business signs in the same moment; what is still missing in Settings is added later
    $a = agreement_of($b);
    if (agreement_waits($b, $a) === '') {
        try { agreement_business_signs($b, $a, '', $now); }
        catch (Throwable $e) { error_log('Agreement ' . $a['id'] . ': ' . $e->getMessage()); }
    }
}

/* Signing an order that is already placed, from its secure link. */
function agreement_sign_order(array $b, array $sig): array
{
    with_lock('agreement', function () use ($b, $sig) {
        if (!agreement_due($b)) throw new InvalidArgumentException('This agreement is signed already, or can\'t be signed any more.');
        agreement_client_signs($b, $sig);
    });
    $a = agreement_of($b);
    // when the order comes with it, its own alert says so; when it's confirmed, the one with the signed copy
    if ($a['status'] !== 'signed' || $b['status'] === 'pending') notify_booking_alert('agreement', 'agreement:client:' . $a['id'], $b, 'Agreement signed by the customer: ' . $b['ref'] . ', ' . $b['name'], 'A customer signed the agreement',
        [h($b['name']) . ' signed the agreement for booking ' . h($b['ref']) . '. ' . h(agreement_state($b, $a)[2])
            . ($b['status'] === 'pending' && !current_invoice($b) ? ' Next: make and email the invoice on the order.' : '')]);
    crm_sync((int) $b['id']);
    return $a;
}

/* Adds the business's signature and makes the finished PDF. $with: the moment the customer
   signed, when both happen together. The emails follow once the booking is confirmed
   (plan_agreement), or at once when someone adds the signature by hand. */
function agreement_business_signs(array $b, array $a, string $by = '', string $with = ''): void
{
    $problem = agreement_problem();
    if ($problem !== '') throw new InvalidArgumentException($problem);
    $a = row('SELECT * FROM agreements WHERE id = ?', [(int) $a['id']]);
    if ($a['status'] !== 'client_signed') throw new InvalidArgumentException('The customer has to sign first.');
    $now = $with !== '' ? $with : now_utc();
    $us = ['name' => trim(setting_now('signer_name')), 'title' => trim(setting_now('signer_title')), 'png' => company_signature(), 'at' => $now, 'by' => $by, 'together' => $with !== ''];
    $pdf = agreement_pdf($a, $b, $us);
    $done = q("UPDATE agreements SET status = 'signed', signer_name = ?, signer_title = ?, signed_at = ?, signed_pdf = ?, signed_size = ?, signed_hash = ?, updated_at = ? WHERE id = ? AND status = 'client_signed'",
        [$us['name'], $us['title'], $now, base64_encode($pdf), strlen($pdf), hash('sha256', $pdf), $now, (int) $a['id']])->rowCount() === 1;
    if (!$done) return; // another request did it a moment ago
    log_event((int) $b['id'], 'agreement', 'The signature of ' . $us['name'] . ' was added to the agreement' . ($by !== '' ? ' by ' . $by : '') . '. The signed copy is saved here.');
    if ($by !== '') auto_now('agreement_signed', 'agreement:' . $a['id'], ['booking' => $b]);
}

/* ---------- the PDF ---------- */
/* An agreement with what is known of it: the customer's signature, and the business's when
   $us is given. */
function agreement_pdf(array $a, array $b, ?array $us = null): string
{
    $date = fn(string $utc) => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(business_tz())->format('m/d/Y');
    $signed = !empty($a['client_sign']);
    $facts = $signed ? (json_decode((string) $a['facts'], true) ?: []) + agreement_facts($b) : agreement_facts($b);
    $sides = [
        'business' => $us ? ['name' => $us['name'], 'title' => $us['title'], 'png' => $us['png'], 'date' => $date($us['at'])] : null,
        'client' => $signed ? ['name' => $a['client_name'], 'title' => (string) $a['client_title'], 'png' => (string) base64_decode((string) $a['client_sign'], true), 'date' => $date($a['client_signed_at'])] : null,
    ];
    $record = $signed ? agreement_record($a, $b, $facts, $us) : null;
    $k = agreement_known($a['file_hash'] ?? AGREEMENTS['shoot']['sha']);
    if (empty($a['file_pdf']) && $k) return agreement_fill((string) file_get_contents($k['file']), $facts, $sides, $record, $k['at']);
    return agreement_details_page($b, $facts, (string) $a['file_name'], $sides, $record);
}

/* The date and time on it, in one line. */
function agreement_when(array $f): string { return $f['day'] === DATE_OPEN ? DATE_OPEN : $f['day'] . ' at ' . $f['time'] . ' Eastern Time'; }

/* The last page: who signed, when and how. */
function agreement_record(array $a, array $b, array $f, ?array $us): Pdf
{
    $when = fn(string $utc) => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(business_tz())->format('F j, Y, g:i A') . ' Eastern Time';
    $name = agreement_title($a);
    $pdf = new Pdf();
    $pdf->text(60, 92, 'Signature record', 22, true, [23, 33, 43]);
    $pdf->text(60, 114, 'Belongs to the ' . $name . ' for booking ' . $b['ref'] . '.', 10.5, false, [90, 100, 110]);
    $y = 154;
    $part = function (string $title, array $rows) use ($pdf, &$y): void {
        $pdf->text(60, $y, $title, 13, true, [23, 33, 43]);
        $y += 22;
        foreach ($rows as $label => $value) {
            if ((string) $value === '') continue;
            $pdf->text(60, $y, $label, 10, false, [90, 100, 110]);
            foreach ($pdf->wrap((string) $value, 382, 10) as $line) { $pdf->text(170, $y, $line, 10, false, [38, 49, 58]); $y += 14; }
            $y += 4;
        }
        $y += 16;
    };
    $part('Order', ['Booking' => $b['ref'], 'Services' => $f['services'], kind_word($b, 'Location', 'Address') => $f['place'], kind_word($b, 'Date and time', 'First meeting') => agreement_when($f), 'Amount' => $f['amount']]
        + ($b['payment_method'] === 'contact' ? ['Payment' => 'Pay later: nothing was paid when the order was placed. ' . setting('business_name') . ' contacts the client to discuss the payment.'] : []));
    $part('Client', [
        'Name' => $a['client_name'] . ($a['client_title'] ? ', ' . $a['client_title'] : ''), 'Email' => $a['client_email'], 'Signed' => $when($a['client_signed_at']),
        'How' => $a['sign_way'] === 'upload' ? 'Added a photo of the signature on the website' : 'Drew the signature on the website',
        'Internet address' => $a['sign_ip'], 'Browser' => $a['sign_agent'],
        'Agreed to' => 'Ticked "I have read and agree to the ' . (in_array('process', $f['agreed'] ?? [], true) ? agreement_kind($b)['process']['name'] . '" and "I have read and agree to the ' : '')
            . $name . '", then signed electronically. The agreement was shown with the details of the order.',
    ]);
    if ($us) $part((string) setting('business_name'), ['Name' => $us['name'] . ', ' . $us['title'], 'Signed' => $when($us['at']),
        'How' => 'Signature on file, added ' . ($us['by'] !== '' ? 'in the dashboard by ' . $us['by'] : 'by the booking system' . ($us['together'] ? ' when the client signed' : ''))]);
    $part('Document', ['Title' => $name, 'Fingerprint' => 'SHA-256 ' . $a['file_hash']]);
    $pdf->text(60, 762, setting('business_name') . ' · ' . $name . ' · Signature record', 8, false, [150, 150, 150]);
    return $pdf;
}

/* What is written on an agreement, and where ($at, from AGREEMENTS): words as [page, x, y, size,
   text, key] and signatures as [page, x, y, w, h, png, key], in points from the bottom left
   of a page of 612 by 792. The PDF and the pages on the order page both use this list. */
function agreement_marks(array $f, array $sides, array $places): array
{
    $m = new Pdf(); // measures text
    $words = $signs = [];
    $put = function (int $page, float $x, float $y, string $s, float $size, string $key = '') use (&$words): void {
        $words[] = ['page' => $page, 'x' => $x, 'y' => $y, 'size' => $size, 'text' => $s, 'key' => $key];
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
    $put(1, 231.5, 512.4, $f['today'], $fit($f['today'], 56));
    $put(1, 63, 496.9, $f['client'], $fit($f['client'], 438));
    foreach ([[$f['services'], [[62, 401.2, 488], [62, 375.2, 488], [62, 349.2, 488]]], [$f['place'], $places['place']]] as [$text, $at]) {
        $size = 10.5;
        $widths = array_column($at, 2);
        while (count($rows = $lines($text, $widths, $size)) > count($at) && $size > 6.5) $size -= 0.25;
        foreach ($at as $i => [$x, $y]) if (isset($rows[$i])) $put(1, $x, $y, $rows[$i], $size);
    }
    // the agreement for a website has no place for a date
    foreach (['day', 'time', 'amount'] as $one) if (isset($places[$one])) $put(1, $places[$one][0], $places[$one][1], $f[$one], $fit($f[$one], 56));

    // page 3: name, title, signature and date of each side
    foreach (['business' => 120.0, 'client' => 378.0] as $who => $x) {
        if (!($side = $sides[$who] ?? null)) continue;
        $put(3, $x + 2, 228, $side['name'], $fit($side['name'], 170));
        $put(3, $x + 2, 202, $side['title'], $fit($side['title'], 170), $who . '.title');
        $put(3, $x + 2, 150, $side['date'], 10.5);
        $signs[] = ['page' => 3, 'x' => $x + 2, 'y' => 172, 'w' => 170, 'h' => 25, 'png' => (string) $side['png'], 'key' => $who];
    }
    return ['words' => $words, 'signs' => $signs];
}

/* Writes all of that into the agreement's own file. The original pages stay as they are:
   the words, the signatures and the record page are added on top, the way PDF calls an
   incremental update, and the empty form fields are taken out. */
function agreement_fill(string $pdf, array $f, array $sides, ?Pdf $record, array $at, string $foot = ''): string
{
    $marks = agreement_marks($f, $sides, $at);
    $on = [1 => '', 3 => ''];
    $put = function (int $page, float $x, float $y, string $s, float $size, string $rgb = '0 0 0') use (&$on): void {
        if ($s !== '') $on[$page] .= sprintf("BT %s rg /F1 %.2F Tf %.2F %.2F Td (%s) Tj ET\n", $rgb, $size, $x, $y, Pdf::escape($s));
    };
    foreach ($marks['words'] as $w) $put($w['page'], $w['x'], $w['y'], $w['text'], $w['size']);
    if ($foot !== '') foreach ([1, 3] as $page) $put($page, 552 - (new Pdf())->width($foot, 7.5), 30, $foot, 7.5, '0.45 0.45 0.45');
    $pictures = '';
    $new = [];
    foreach ($marks['signs'] as $i => $s) {
        if (!($ink = $s['png'] === '' ? null : png_ink($s['png']))) continue;
        $n = 26 + 2 * $i;
        $on[$s['page']] .= Pdf::inkAt('Ink' . $n, $ink, $s['x'], $s['y'], $s['w'], $s['h']);
        $pictures .= " /Ink$n $n 0 R";
        [$new[$n], $new[$n + 1]] = Pdf::inkObjects($ink, $n + 1);
    }

    $stream = fn(string $data) => ['<< /Length ' . strlen($data) . ' >>', $data];
    $page = fn(string $contents, string $more = '') => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> /XObject << /Im1 6 0 R' . $more . ' >> >> /Contents [' . $contents . '] >>';
    $new += [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        8 => $page('7 0 R 22 0 R'),
        12 => $page('11 0 R 23 0 R', $pictures),
        22 => $stream($on[1]),
        23 => $stream($on[3]),
    ];
    if ($record) $new += [2 => '<< /Type /Pages /Kids [8 0 R 10 0 R 12 0 R 25 0 R] /Count 4 >>', 24 => $stream($record->content()), 25 => $page('24 0 R')];
    ksort($new);
    if (!preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', $pdf, $x)) throw new RuntimeException('The agreement\'s file can\'t be read.');
    if (!str_ends_with($pdf, "\n")) $pdf .= "\n";
    $table = '';
    foreach ($new as $n => $body) {
        $table .= sprintf("%d 1\n%010d 00000 n \n", $n, strlen($pdf));
        $pdf .= "$n 0 obj\n" . (is_array($body) ? $body[0] . "\nstream\n" . $body[1] . "\nendstream" : $body) . "\nendobj\n";
    }
    $start = strlen($pdf);
    return $pdf . "xref\n" . $table . "trailer\n<< /Size 30 /Root 1 0 R /Info 21 0 R /Prev " . $x[1] . " >>\nstartxref\n$start\n%%EOF\n";
}

/* For an agreement we don't know the blanks of (a new version uploaded later): a file of
   its own with the order's details and the signatures, which goes with the document. */
function agreement_details_page(array $b, array $f, string $title, array $sides, ?Pdf $record): string
{
    $pdf = new Pdf();
    $pdf->text(60, 80, 'Order details and signatures', 20, true);
    $pdf->text(60, 104, 'Part of the attached document: ' . $title, 10.5);
    $y = 146;
    foreach (['Agreement date' => $f['today'], 'Client' => $f['client'], 'Order' => $b['ref'], 'Services' => $f['services'], 'Location' => $f['place'],
        'Date and time' => agreement_when($f), 'Total' => $f['amount']] as $label => $value) {
        $pdf->text(60, $y, $label, 10.5, true);
        foreach ($pdf->wrap($value, 372, 10.5) as $line) { $pdf->text(180, $y, $line, 10.5); $y += 15; }
        $y += 7;
    }
    foreach (['business' => [60, (string) setting('business_name')], 'client' => [318, 'Client']] as $who => [$x, $name]) {
        $pdf->text($x, 520, $name, 11, true);
        $side = $sides[$who] ?? null;
        foreach (['Name' => 'name', 'Title' => 'title', 'Signature' => 'png', 'Date' => 'date'] as $label => $k) {
            $i = ['name' => 0, 'title' => 1, 'png' => 2, 'date' => 3][$k];
            $pdf->text($x, 564.5 + 26 * $i, $label . ':', 10);
            $pdf->line($x + 58, 570.5 + 26 * $i, $x + 234, 570.5 + 26 * $i, 0.6, [150, 150, 150]);
            if (!$side) continue;
            if ($k === 'png') $pdf->ink((string) $side['png'], $x + 60, 592, 170, 28);
            else $pdf->text($x + 60, 565.5 + 26 * $i, $pdf->wrap((string) $side[$k], 172, 10.5)[0] ?? '', 10.5);
        }
    }
    if ($record) $pdf->addContent($record->content());
    return $pdf->output($title);
}

/* The files of an agreement as [name, type, data]: the signed copy, or how far it is, and
   the document itself when the signatures are in a file of their own. */
function agreement_files(int $id): array
{
    $a = row('SELECT * FROM agreements WHERE id = ?', [$id]);
    $b = $a ? booking_by_id((int) $a['booking_id']) : null;
    if (!$b || $a['status'] === 'cancelled') return [];
    $data = (int) $a['signed_size'] > 0 ? base64_decode((string) $a['signed_pdf'], true) : agreement_pdf($a, $b);
    if ($data === false) return [];
    $files = [[($a['status'] === 'signed' ? 'Signed-Agreement-' : 'Agreement-') . $b['ref'] . '.pdf', 'application/pdf', $data]];
    if (!empty($a['file_pdf'])) $files[] = [(trim(preg_replace('/[^A-Za-z0-9]+/', '-', (string) $a['file_name']), '-') ?: 'Agreement') . '.pdf', 'application/pdf', (string) base64_decode((string) $a['file_pdf'], true)];
    return $files;
}

/* ---------- asking for a signature ---------- */
/* The automation's work, from a planned run. */
function agreement_send_due(array $b): array|string|bool
{
    if (agreement_of($b)) return 'Not needed: the customer signed or has the link already.';
    if (!agreement_due($b)) return 'Not needed: the order was cancelled or finished.';
    return agreement_ask($b);
}

/* Emails the customer the secure link to sign, on a new agreement. */
function agreement_ask(array $b, string $by = ''): bool
{
    if (!in_array($b['status'], ['pending', 'confirmed'], true)) throw new InvalidArgumentException('This order is cancelled or finished.');
    if ((int) $b['total_cents'] <= 0) throw new InvalidArgumentException('Set the price first: it\'s written in the agreement.');
    $id = with_lock('agreement', function () use ($b) {
        $doc = agreement_document($b, true);
        if (!$doc) throw new InvalidArgumentException('No document is marked as an agreement on the Documents page.');
        $a = agreement_of($b);
        if ($a && $a['status'] === 'sent') return (int) $a['id']; // the same link again
        if ($a && $a['status'] === 'client_signed') update('agreements', (int) $a['id'], ['status' => 'cancelled', 'error' => 'A new signature was asked for.', 'updated_at' => now_utc()]);
        return insert('agreements', ['booking_id' => (int) $b['id'], 'status' => 'sent', 'provider' => 'website', 'file_name' => mb_substr($doc['title'], 0, 160), 'file_hash' => hash('sha256', $doc['data']),
            'file_pdf' => $doc['known'] ? null : base64_encode($doc['data']), 'client_name' => $b['name'], 'client_email' => $b['email'], 'sent_at' => now_utc(), 'created_at' => now_utc(), 'updated_at' => now_utc()]);
    });
    $rows = booking_rows_short($b, ['Total']);
    $ok = send_template('agreement_request', ['booking' => $b, 'vars' => booking_vars($b), 'rows' => $rows, 'button' => ['Read and sign', booking_link($b) . '&sign=1'],
        'key' => $by === '' ? 'customer:agreement_request:' . $id : null]);
    log_event((int) $b['id'], $ok ? 'agreement' : 'email_failed', ($ok ? 'Link to sign the agreement emailed to ' : 'Could not email the link to sign the agreement to ') . $b['email'] . ($by !== '' ? ', by ' . $by : '') . '.');
    return $ok;
}

/* Takes an unsigned one back, so its link no longer asks for a signature. */
function agreement_cancel(array $b, array $a, string $why): bool
{
    if (q("UPDATE agreements SET status = 'cancelled', error = ?, updated_at = ? WHERE id = ? AND status = 'sent'", [$why, now_utc(), (int) $a['id']])->rowCount() !== 1) return false;
    log_event((int) $b['id'], 'agreement', 'The agreement was taken back. ' . $why);
    return true;
}

/* ---------- the business's signature ---------- */
function agreement_sign_due(array $b): array|string
{
    $a = agreement_of($b);
    if (!$a || $a['status'] !== 'client_signed') return 'Not needed: it\'s signed already, or waits for the customer.';
    if ($b['status'] === 'cancelled') return 'Not needed: the booking was cancelled.';
    $waits = agreement_waits($b, $a);
    if ($waits !== '') return ['status' => 'pending', 'detail' => 'Waiting. ' . $waits, 'again' => gmdate('Y-m-d H:i:s', time() + 3600)];
    agreement_business_signs($b, $a);
    if (in_array($b['status'], ['confirmed', 'completed'], true)) auto_now('agreement_signed', 'agreement:' . $a['id'], ['booking' => $b]); // otherwise when it's confirmed
    return ['status' => 'successful', 'detail' => 'Signed by ' . setting_now('signer_name') . '.'];
}

/* Agreements that waited for the settings are signed now. */
function agreements_release(): void
{
    q("UPDATE automation_runs SET due_at = ? WHERE automation = 'agreement_sign' AND status = 'pending'", [now_utc()]);
    process_due_runs_later();
}

/* Tells the business, once, with the signed copy. */
function agreement_alert(array $b, array $a): void
{
    if (run_find('alert_agreement', 'agreement:signed:' . $a['id'])) return;
    notify_booking_alert('agreement', 'agreement:signed:' . $a['id'], $b, 'Agreement signed: ' . $b['ref'] . ', ' . $b['name'], 'An agreement was signed',
        ['The agreement for booking ' . h($b['ref']) . ' is signed by ' . h($a['client_name']) . ' and by you. The signed copy is attached and saved with the order.'], [], ['agreement' => (int) $a['id']]);
}

/* The signed copy, ready to send: signed by both, with its PDF. Null for anything less, so
   an unfinished one is never sent as the signed one. */
function agreement_signed_copy(array $b): ?array
{
    $a = agreement_of($b);
    return $a && $a['status'] === 'signed' && (int) $a['signed_size'] > 0 ? $a : null;
}

/* The booking confirmations of an order that went out, each with what was attached. */
function confirmations_sent(array $b): array
{
    return array_map(fn($r) => json_decode((string) $r['files'], true) ?: [],
        rows("SELECT files FROM email_log WHERE booking_id = ? AND dedupe_key = ? AND status <> 'failed'", [(int) $b['id'], 'customer:confirmation:' . $b['id']]));
}

/* The signed copy on its own, for when it wasn't in the booking confirmation: the agreement
   was signed after it, or the booking was confirmed by hand. The coupon is in the same
   email, unless the customer has it from the confirmation. */
function send_signed_agreement(array $b): bool|string|array
{
    $a = agreement_signed_copy($b);
    if (!$a) return 'Not sent: the agreement isn\'t signed.';
    agreement_alert($b, $a);
    $sent = confirmations_sent($b);
    if (in_array((int) $a['id'], array_map(fn($f) => (int) ($f['agreement'] ?? 0), $sent), true)) return 'The signed copy went out with the booking confirmation.';
    $first = run_find('booking_confirmation', 'booking:' . $b['id']);
    if ($first && $first['status'] === 'pending') return ['status' => 'pending', 'detail' => 'Waiting. The booking confirmation goes first.', 'again' => gmdate('Y-m-d H:i:s', time() + 120)];
    $rows = booking_rows_short($b);
    $coupon = $sent ? '' : coupon_html();
    if ($coupon !== '') $rows += coupon_row('agreement_signed', $b);
    $ok = send_template('agreement_signed', ['booking' => $b, 'vars' => ['coupon' => ['html' => $coupon]] + booking_vars($b), 'rows' => $rows, 'button' => ['View your booking', booking_link($b)],
        'files' => ['agreement' => (int) $a['id']], 'key' => 'customer:agreement_signed:' . $a['id']]);
    log_event((int) $b['id'], $ok ? 'email' : 'email_failed', ($ok ? 'Signed agreement emailed to ' : 'Could not email the signed agreement to ') . $b['email'] . '.');
    return $ok;
}

/* ---------- what the customer sees ---------- */
/* On the page of an order that is placed. page: what to read and sign, while it's due. */
function agreement_public(array $b): ?array
{
    $a = agreement_of($b);
    if (agreement_due($b, $a)) return ['status' => 'to_sign', 'label' => 'Waiting for your signature', 'pdf' => '', 'page' => agreement_page($b)];
    if (!$a || !in_array($a['status'], ['client_signed', 'signed'], true)) return null;
    return ['status' => $a['status'], 'label' => $a['status'] === 'signed' ? 'Signed by both of us' : 'Signed by you', 'pdf' => app_url('api/agreement.php?ref=' . $b['ref'] . '&t=' . $b['token']), 'page' => null,
        // the business's signature follows in a moment: the page looks again
        'soon' => $a['status'] === 'client_signed' && agreement_waits($b, $a) === ''];
}
