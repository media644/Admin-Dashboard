<?php
/* The words of every email customers get. The originals are here; the owner can change
   each one on the dashboard (Automations, Email templates), and only changed ones are
   stored (table email_templates). Words in {braces} are filled in for each customer.
   A blank line starts a new paragraph, [words](https://address) makes a link, and
   {details} is where the table with the details and the button go. */
defined('CDI') || exit;

/* key => [name, when it goes out, subject, heading, text, the {words} it can use] */
const EMAIL_TEMPLATES = [
    'inquiry_confirmation' => ['Inquiry received', 'Right after someone sends a message on the website.',
        'We received your message', 'Thanks for getting in touch',
        "Hi {first_name}, thanks for writing to us. We received your message and will reply within one business day.\n\nIf it's urgent, call us at {business_phone}.\n\n{details}",
        ['service']],
    'order_confirmation' => ['Order received', 'When an order is placed but isn\'t confirmed yet: an invoice has to be paid first, or part of the price confirmed.',
        'We received your order ({booking})', 'We received your order',
        "Hi {first_name}, thanks for your order. {payment}\n\n{agreement}\n\n{details}\n\nNeed to change something? Reply to this email or call {business_phone}.",
        ['booking', 'service', 'package', 'date', 'time', 'address', 'total', 'payment', 'agreement']],
    'booking_confirmation' => ['Booking confirmed', 'When a booking is confirmed: once it\'s paid, or right away with Book now, pay later. The invoice, the signed agreement, the coupon and the Client Guide for the service are all in this one email.',
        'Your shoot is booked ({booking})', 'Your shoot is booked',
        "Hi {first_name}, your shoot is confirmed for {date} at {time} Eastern Time. {payment}\n\n{agreement} {guide}\n\n{coupon}\n\n{details}\n\nNeed to change something? Reply to this email or call {business_phone}.",
        ['booking', 'service', 'package', 'date', 'time', 'address', 'total', 'payment', 'agreement', 'guide', 'coupon']],
    'reminder_24h' => ['Reminder, 24 hours before', '24 hours before the shoot.',
        'Reminder: your shoot is {when}', 'Your shoot is {when}',
        "Hi {first_name}, a friendly reminder that your shoot is {when} Eastern Time.\n\nPlease have the location ready and open for our team. If something changed, call us at {business_phone}.\n\n{details}",
        ['when', 'booking', 'service', 'package', 'date', 'time', 'address']],
    'reminder_1h' => ['Reminder, 1 hour before', '1 hour before the shoot.',
        'Your shoot starts at {time}', 'See you soon',
        "Hi {first_name}, your shoot starts at {time} Eastern Time. If you need us before then, call {business_phone}.\n\n{details}",
        ['when', 'booking', 'service', 'package', 'date', 'time', 'address']],
    'preshoot' => ['Getting ready for the shoot', 'With the pre shoot documents for the customer\'s service. When it goes out is set on the Automations page.',
        'Get ready for your shoot ({booking})', 'Get ready for your shoot',
        "Hi {first_name}, your shoot is on {date} at {time} Eastern Time. Please read this before we arrive, so everything is ready: {documents}. It's attached to this email.\n\n{details}\n\nQuestions? Reply to this email or call {business_phone}.",
        ['documents', 'booking', 'service', 'package', 'date', 'time', 'address']],
    'payment_confirmation' => ['Payment received', 'After each payment that comes later than the booking. A payment made while booking is confirmed in the booking email.',
        'Payment received ({booking})', 'Payment received',
        "Hi {first_name}, thanks, we received your payment of {amount} for booking {booking}. {payment}\n\n{details}",
        ['amount', 'booking', 'invoice', 'balance', 'payment']],
    'payment_failed' => ['Payment failed', 'When a bank payment fails, or a card was declined and the customer didn\'t pay another way within 10 minutes.',
        'Your payment didn\'t go through ({booking})', 'Your payment didn\'t go through',
        "Hi {first_name}, your payment of {amount} for booking {booking} didn't go through, and nothing was taken. {payment}\n\n{details}\n\nNeed help? Reply to this email or call {business_phone}.",
        ['amount', 'booking', 'payment']],
    'invoice_delivery' => ['Invoice', 'When you send an invoice from an order.',
        'Your invoice {invoice}', 'Your invoice {invoice}',
        "Hi {first_name}, here is your invoice for booking {booking}. It's attached as a PDF. {payment}\n\n{how_to_pay}\n\n{details}\n\nQuestions about this invoice? Reply to this email or call {business_phone}.",
        ['invoice', 'booking', 'balance', 'due_date', 'total', 'payment', 'how_to_pay']],
    'invoice_reminder' => ['Invoice reminder, before it\'s due', 'On the days before the due date set on the Automations page.',
        'Invoice {invoice} is due on {due_date}', 'Your invoice is due soon',
        "Hi {first_name}, a friendly reminder that invoice {invoice} for booking {booking} is due on {due_date}. {balance} is left to pay.\n\n{how_to_pay}\n\n{details}\n\nQuestions about this invoice? Reply to this email or call {business_phone}.",
        ['invoice', 'booking', 'balance', 'due_date', 'how_to_pay']],
    'invoice_due' => ['Invoice due today', 'On the due date, while the invoice isn\'t paid.',
        'Invoice {invoice} is due today', 'Your invoice is due today',
        "Hi {first_name}, invoice {invoice} for booking {booking} is due today. {balance} is left to pay.\n\n{how_to_pay}\n\n{details}\n\nQuestions about this invoice? Reply to this email or call {business_phone}.",
        ['invoice', 'booking', 'balance', 'due_date', 'how_to_pay']],
    'invoice_overdue' => ['Invoice overdue', 'On the days after the due date set on the Automations page, while the invoice isn\'t paid.',
        'Invoice {invoice} is overdue', 'Your invoice is overdue',
        "Hi {first_name}, invoice {invoice} for booking {booking} was due on {due_date}, and {balance} is still to pay. Please pay it as soon as you can.\n\n{how_to_pay}\n\n{details}\n\nIf there's a problem with this invoice, reply to this email or call {business_phone}.",
        ['invoice', 'booking', 'balance', 'due_date', 'how_to_pay']],
    'agreement_request' => ['Agreement to sign', 'When you ask for a signature on an order, or set the price of one that was placed without a signature. The button opens the agreement.',
        'Please sign your Media Services Agreement ({booking})', 'Your agreement is ready to sign',
        "Hi {first_name}, the Media Services Agreement for your shoot on {date} is ready. Please read and sign it with the button below. It takes a minute, on a phone or a computer. We can't start work until it's signed.\n\n{details}\n\nQuestions? Reply to this email or call {business_phone}.",
        ['booking', 'service', 'package', 'date', 'time', 'address', 'total']],
    'agreement_signed' => ['Signed agreement', 'When the agreement is signed after the booking confirmation went out, or the booking was confirmed by hand. The signed copy is attached. Otherwise it goes with the confirmation.',
        'Your signed agreement ({booking})', 'Your agreement is signed',
        "Hi {first_name}, the Media Services Agreement for booking {booking} is now signed by both of us. Your copy is attached. Please keep it.\n\n{coupon}\n\n{details}",
        ['booking', 'service', 'date', 'time', 'coupon']],
    'status_confirmed' => ['Order update: confirmed', 'When you confirm a booking on the dashboard and choose to email the customer.',
        'Your shoot is confirmed ({booking})', 'Your shoot is confirmed',
        "Hi {first_name}, your shoot is confirmed. Here are the details.\n\n{note}\n\n{details}",
        ['booking', 'service', 'date', 'time', 'address', 'note']],
    'status_rescheduled' => ['Order update: new time', 'When you move a booking on the dashboard and choose to email the customer.',
        'Your shoot has a new time ({booking})', 'Your shoot has a new time',
        "Hi {first_name}, your shoot has been moved to {date} at {time} Eastern Time.\n\n{note}\n\n{details}",
        ['booking', 'service', 'date', 'time', 'address', 'note']],
    'status_scheduled' => ['Order update: date set', 'When you add the date to an order that was placed without one, and choose to email the customer.',
        'Your shoot has a date ({booking})', 'Your shoot has a date',
        "Hi {first_name}, your shoot is set for {date} at {time} Eastern Time.\n\n{note}\n\n{details}\n\nDoes another time suit you better? Reply to this email or call {business_phone}.",
        ['booking', 'service', 'date', 'time', 'address', 'note']],
    'status_cancelled' => ['Order update: cancelled', 'When you cancel a booking on the dashboard and choose to email the customer.',
        'Your booking was cancelled ({booking})', 'Your booking was cancelled',
        "Hi {first_name}, your booking has been cancelled. If this is unexpected, reply to this email or call {business_phone}.\n\n{note}\n\n{details}",
        ['booking', 'service', 'date', 'time', 'note']],
    'delivery' => ['Media delivered', 'When you deliver the finished media with a download link.',
        'Your media is ready ({booking})', 'Your media is ready',
        "Hi {first_name}, your finished media for booking {booking} is ready. Download it with the button below.\n\nThe link stays active for 90 days, so please save your files soon. If you would like a change, tell us within 72 hours. Two rounds of changes are included.\n\n{note}\n\n{details}\n\nThank you for choosing us.",
        ['booking', 'service', 'date', 'note']],
    'completed' => ['Project completed', 'When you mark an order completed without a download link and choose to email the customer.',
        'Thanks for working with us ({booking})', 'Thanks for working with us',
        "Hi {first_name}, your project is complete. Thank you for choosing us.\n\n{note}\n\n{details}",
        ['booking', 'service', 'date', 'note']],

    // orders without a date, like construction progress: these take the place of the ones above
    'open_booking_confirmation' => ['No date yet: booking confirmed', 'When a booking without a date is confirmed, for example construction progress: once it\'s paid, or right away with Pay Later – We Will Contact You.',
        'Your project is booked ({booking})', 'Your project is booked',
        "Hi {first_name}, your project is confirmed. {plan} {payment}\n\n{agreement} {guide}\n\n{coupon}\n\n{details}\n\nNeed to change something? Reply to this email or call {business_phone}.",
        ['booking', 'service', 'package', 'plan', 'address', 'total', 'payment', 'agreement', 'guide', 'coupon']],
    'open_agreement_request' => ['No date yet: agreement to sign', 'When you ask for a signature on an order without a date. The button opens the agreement.',
        'Please sign your Media Services Agreement ({booking})', 'Your agreement is ready to sign',
        "Hi {first_name}, the Media Services Agreement for your project is ready. Please read and sign it with the button below. It takes a minute, on a phone or a computer. We can't start work until it's signed.\n\n{details}\n\nQuestions? Reply to this email or call {business_phone}.",
        ['booking', 'service', 'package', 'address', 'total']],
    'open_status_confirmed' => ['No date yet: update, confirmed', 'When you confirm a booking without a date on the dashboard and choose to email the customer.',
        'Your project is confirmed ({booking})', 'Your project is confirmed',
        "Hi {first_name}, your project is confirmed. {plan}\n\n{note}\n\n{details}",
        ['booking', 'service', 'plan', 'address', 'note']],

    // websites: these take the place of the ones above on a web development order
    'web_order_confirmation' => ['Website: order received', 'When a website is ordered but isn\'t confirmed yet: we wait for the first payment, or a price to confirm.',
        'We received your order ({booking})', 'We received your order',
        "Hi {first_name}, thanks for choosing us for your website. {payment}\n\n{agreement}\n\n{details}\n\nNeed to change something? Reply to this email or call {business_phone}.",
        ['booking', 'service', 'package', 'date', 'time', 'meeting', 'address', 'total', 'payment', 'agreement']],
    'web_booking_confirmation' => ['Website: order confirmed', 'When the first payment for a website, or all of it, arrives, or right away with Pay Later – We Will Contact You.',
        'Your website project is booked ({booking})', 'Your website project is booked',
        "Hi {first_name}, your website project is booked. {payment}\n\n{plan} {meeting}\n\nBefore we meet, think about the pages you need and gather your logo, photos and text. After the meeting we confirm the final scope and price with you in writing.\n\n{agreement} {guide}\n\n{coupon}\n\n{details}\n\nNeed to change something? Reply to this email or call {business_phone}.",
        ['booking', 'service', 'package', 'plan', 'date', 'time', 'meeting', 'address', 'total', 'payment', 'agreement', 'guide', 'coupon']],
    'web_reminder_24h' => ['Website: reminder, 24 hours before', '24 hours before the first meeting.',
        'Reminder: our meeting is {when}', 'Our meeting is {when}',
        "Hi {first_name}, a friendly reminder that we talk about your website {when} Eastern Time. {meeting}\n\nIf something changed, call us at {business_phone}.\n\n{details}",
        ['when', 'booking', 'service', 'package', 'date', 'time', 'meeting', 'address']],
    'web_reminder_1h' => ['Website: reminder, 1 hour before', '1 hour before the first meeting.',
        'Our meeting starts at {time}', 'Talk to you soon',
        "Hi {first_name}, our meeting about your website starts at {time} Eastern Time. {meeting}\n\nIf you need us before then, call {business_phone}.\n\n{details}",
        ['when', 'booking', 'service', 'package', 'date', 'time', 'meeting', 'address']],
    'web_agreement_request' => ['Website: agreement to sign', 'When you ask for a signature on a website order. The button opens the agreement.',
        'Please sign your Web Development Agreement ({booking})', 'Your agreement is ready to sign',
        "Hi {first_name}, the Web Development Agreement for your website is ready. Please read and sign it with the button below. It takes a minute, on a phone or a computer. We can't start work until it's signed.\n\n{details}\n\nQuestions? Reply to this email or call {business_phone}.",
        ['booking', 'service', 'package', 'date', 'time', 'address', 'total']],
    'web_agreement_signed' => ['Website: signed agreement', 'When the agreement is signed after the order confirmation went out, or the order was confirmed by hand. The signed copy is attached. Otherwise it goes with the confirmation.',
        'Your signed agreement ({booking})', 'Your agreement is signed',
        "Hi {first_name}, the Web Development Agreement for booking {booking} is now signed by both of us. Your copy is attached. Please keep it.\n\n{coupon}\n\n{details}",
        ['booking', 'service', 'date', 'time', 'coupon']],
    'web_status_confirmed' => ['Website: update, confirmed', 'When you confirm a website order on the dashboard and choose to email the customer.',
        'Your website project is confirmed ({booking})', 'Your website project is confirmed',
        "Hi {first_name}, your website project is confirmed. {plan} {meeting}\n\n{note}\n\n{details}",
        ['booking', 'service', 'plan', 'date', 'time', 'meeting', 'address', 'note']],
    'web_status_rescheduled' => ['Website: update, new meeting time', 'When you move the first meeting on the dashboard and choose to email the customer.',
        'Our meeting has a new time ({booking})', 'Our meeting has a new time',
        "Hi {first_name}, our first meeting has been moved to {date} at {time} Eastern Time. {meeting}\n\n{note}\n\n{details}",
        ['booking', 'service', 'date', 'time', 'meeting', 'address', 'note']],
    'web_status_scheduled' => ['Website: update, meeting date set', 'When you add the first meeting\'s date to an order and choose to email the customer.',
        'Our first meeting has a date ({booking})', 'Our first meeting has a date',
        "Hi {first_name}, our first meeting is set for {date} at {time} Eastern Time. {meeting}\n\n{note}\n\n{details}\n\nDoes another time suit you better? Reply to this email or call {business_phone}.",
        ['booking', 'service', 'date', 'time', 'meeting', 'address', 'note']],
    'web_final_payment' => ['Website: final payment', 'When you ask for the final payment on a website order.',
        'Your website is ready to go live ({booking})', 'Your website is ready to go live',
        "Hi {first_name}, your website is ready. The final payment of {balance} is due by {due_date}, and once it's paid we put your website live.\n\n{how_to_pay}\n\n{details}\n\nQuestions? Reply to this email or call {business_phone}.",
        ['invoice', 'booking', 'balance', 'due_date', 'total', 'how_to_pay']],
    'web_delivery' => ['Website: live', 'When you put a website live from its order.',
        'Your website is live ({booking})', 'Your website is live',
        "Hi {first_name}, your new website is live. Open it with the button below.\n\n{note}\n\n{details}\n\nThank you for choosing us.",
        ['booking', 'service', 'package', 'note']],
];

/* The email a booking really gets: a website order has its own words for some of them, and
   so has an order without a date yet. */
function template_for(string $key, ?array $b): string
{
    if ($b && is_web($b) && isset(EMAIL_TEMPLATES['web_' . $key])) return 'web_' . $key;
    return $b && !has_day($b) && isset(EMAIL_TEMPLATES['open_' . $key]) ? 'open_' . $key : $key;
}

/* What each {word} stands for, with an example for the preview. */
const TEMPLATE_WORDS = [
    'first_name' => ['The customer\'s first name', 'Jordan'],
    'name' => ['The customer\'s full name', 'Jordan Miles'],
    'business_name' => ['Your business name', ''],
    'business_phone' => ['Your phone number', ''],
    'business_email' => ['Your email address', ''],
    'booking' => ['The order number', 'CDI-EXAMPLE'],
    'service' => ['The service', 'Residential Real Estate'],
    'package' => ['The package', 'Example package'],
    'date' => ['The day of the shoot or the first meeting', 'Monday, March 1, 2027'],
    'time' => ['The start time', '10:00 AM'],
    'when' => ['Today or tomorrow, with the start time', 'tomorrow at 10:00 AM'],
    'plan' => ['When it happens, or that you plan the dates with the customer', 'We\'ll plan the dates with you.'],
    'meeting' => ['How the first meeting for a website happens', 'Phone call. We call you at the number you gave us.'],
    'address' => ['The shoot\'s address, or the business address', '100 Example St, Ponte Vedra, FL 32081'],
    'total' => ['The order\'s total', '$100.00'],
    'amount' => ['The payment\'s amount', '$100.00'],
    'balance' => ['What is left to pay', '$100.00'],
    'invoice' => ['The invoice number', 'INV-0000-0000'],
    'due_date' => ['The invoice\'s due date', 'Mar 31, 2027'],
    'documents' => ['The names of the attached documents', 'Residential pre shoot checklist'],
    'payment' => ['What happens next with the payment. It depends on how the customer pays', 'Your payment went through, and your paid invoice is attached.'],
    'agreement' => ['A line about their agreement: signed, or still to sign', 'Your signed Media Services Agreement is attached. Please keep it.'],
    'guide' => ['A line naming the other documents in this email, like the Client Guide for their service. Which ones go with it is set on the Documents page', 'Also attached: Residential Real Estate Client Guide. Please read it before your shoot.'],
    'coupon' => ['The thank you coupon for their next order. Its code and percent are in Settings, Payments', 'As a thank you for choosing us, here is 10% off your next service. Your coupon code is CDI10. Enter it with your details on your next order, with the same email address.'],
    'how_to_pay' => ['How the invoice can be paid', 'Pay online with the button below.'],
    'note' => ['The note you type on the order', ''],
    'details' => ['The table with the details, and the button', ''],
];

/* A template as it is now: the owner's words, or the original. */
function email_template(string $key): array
{
    static $changed = null;
    if ($changed === null) {
        $changed = [];
        try { foreach (rows('SELECT * FROM email_templates') as $r) $changed[$r['k']] = $r; }
        catch (Throwable $e) { error_log('Email templates: ' . $e->getMessage()); }
    }
    $t = EMAIL_TEMPLATES[$key];
    $own = $changed[$key] ?? null;
    return [
        'key' => $key, 'name' => $t[0], 'when' => $t[1],
        'subject' => $own['subject'] ?? $t[2], 'title' => ($own['title'] ?? '') !== '' ? $own['title'] : $t[3], 'body' => $own['body'] ?? $t[4],
        'words' => array_merge(['first_name', 'name'], $t[5], ['business_name', 'business_phone', 'business_email', 'details']),
        'changed' => $own !== null,
    ];
}

/* The {words} a text uses that don't exist for this email. */
function template_unknown_words(array $t, string $text): array
{
    preg_match_all('/\{([a-z_]*)\}/i', $text, $m);
    return array_values(array_unique(array_filter($m[1], fn($w) => !in_array($w, $t['words'], true))));
}

/* Fills a template. $vars: word => plain text, or ['html' => ...] for ready made HTML.
   Returns [subject, heading, paragraphs before the details, paragraphs after]. */
function fill_template(array $t, array $vars): array
{
    $vars += ['business_name' => setting('business_name'), 'business_phone' => setting('phone'), 'business_email' => setting('email'), 'note' => '', 'payment' => ''];
    $plain = fn(string $s) => trim(preg_replace('/\s+/u', ' ', preg_replace_callback('/\{([a-z_]+)\}/', function ($m) use ($vars) {
        $v = $vars[$m[1]] ?? '';
        return is_array($v) ? html_entity_decode(strip_tags($v['html']), ENT_QUOTES, 'UTF-8') : (string) $v;
    }, $s)));
    $html = function (string $para) use ($vars): string {
        $s = preg_replace_callback('/\[([^\]]+)\]\(((?:https?:\/\/|mailto:|tel:)[^\s)]+)\)/', fn($m) => '<a href="' . $m[2] . '" style="color:#000;font-weight:600">' . $m[1] . '</a>', h($para));
        $s = preg_replace_callback('/\{([a-z_]+)\}/', function ($m) use ($vars) {
            $v = $vars[$m[1]] ?? '';
            return is_array($v) ? $v['html'] : nl2br(h((string) $v));
        }, $s);
        return trim(preg_replace('/ {2,}/', ' ', str_replace("\n", '<br>', $s)));
    };
    $before = [];
    $after = [];
    $seen = false;
    foreach (preg_split('/\n\s*\n/', str_replace("\r\n", "\n", trim($t['body']))) as $para) {
        $para = trim($para);
        if (str_contains($para, '{details}')) {
            $seen = true;
            $para = trim(str_replace('{details}', '', $para));
        }
        $out = $html($para);
        if ($out === '') continue;
        if ($seen) $after[] = $out; else $before[] = $out;
    }
    return [mb_substr($plain($t['subject']), 0, 200), $plain($t['title']), $before, $after];
}

/* What a booking (and its invoice) puts in the {words}. */
function booking_vars(array $b, ?array $inv = null): array
{
    $day = $b['day'];
    $today = now_local()->format('Y-m-d');
    $tomorrow = now_local()->modify('+1 day')->format('Y-m-d');
    $time = nice_time($b['start_time']);
    $v = [
        'first_name' => first_name($b['name']), 'name' => $b['name'], 'booking' => $b['ref'],
        'service' => $b['service_name'], 'package' => (string) $b['package_name'],
        // an order without a date: {plan} says what happens, the others only fill a gap
        'plan' => has_day($b) ? (is_web($b) ? 'Your first meeting is on ' . nice_date($day) . ' at ' . $time . ' Eastern Time.' : 'Your shoot is on ' . nice_date($day) . ' at ' . $time . ' Eastern Time.') : plan_words($b),
        'date' => has_day($b) ? nice_date($day) : 'a day we plan with you', 'time' => has_day($b) ? $time : 'a time that suits you',
        'when' => !has_day($b) ? 'on a day we plan with you' : ($day === $today ? 'today' : ($day === $tomorrow ? 'tomorrow' : 'on ' . nice_date($day))) . ' at ' . $time,
        'address' => booking_address($b),
        'total' => $b['total_cents'] === null ? 'to be confirmed' : money((int) $b['total_cents'], true),
        'meeting' => is_web($b) ? meeting_words($b) : '',
    ];
    if ($inv) $v += ['invoice' => $inv['number'], 'due_date' => rest_open($inv) ? kind_word($b, 'the delivery', 'the launch') : short_day($inv['due_on']), 'balance' => money(owed_now($b, $inv), true)];
    return $v;
}

/* Sends one of these emails to a customer. $o:
     to          the address
     vars        the {words}
     rows        label => value table, button => [words, url]
     key         names the event: the same one is never emailed twice
     booking     the booking it's about (its documents for this email are attached)
     files       ['invoice' => id, 'agreement' => id, 'docs' => [ids]]
     type        what the email log calls it */
function send_template(string $key, array $o): bool
{
    $b = $o['booking'] ?? null;
    $t = email_template(template_for($key, $b));
    [$subject, $title, $before, $after] = fill_template($t, $o['vars'] ?? []);
    $ref = $o['files'] ?? [];
    $docs = array_map('intval', array_column(documents_attached($key, $b), 'id'));
    if ($docs) $ref['docs'] = array_values(array_unique(array_merge($ref['docs'] ?? [], $docs)));
    $rows = $o['rows'] ?? [];
    $button = $o['button'] ?? null;
    return send_mail($o['to'] ?? $b['email'], $subject, email_text($title, $before, $rows, $button, $after), email_html($title, $before, $rows, $button, $after),
        (string) setting('email'), mail_files($ref), [
            'kind' => 'customer', 'type' => $o['type'] ?? $key, 'key' => $o['key'] ?? null,
            'booking_id' => $b ? (int) $b['id'] : null, 'files_ref' => $ref ?: null,
        ]);
}
