<?php
/* The agreement of an order as a PDF while it's being signed: the official pages with
   the order's details, the business's signature and the customer's, as far as they are
   there. Pressing Open the PDF on the order page does two things at once: it posts the
   details under a random key ({d, order}: the same as quote.php plus sign, or {ref, t,
   sign} for an order that is already placed), and opens ?d=key in a new tab. So nothing
   personal is in the address, and it's a plain link that every phone opens. The details
   are deleted after ten minutes. */
require __DIR__ . '/../app/api.php';

/* It opens in a tab of its own, so a problem is a sentence to read there. */
function draft_problem(string $text, int $code): never
{
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Agreement</title>'
        . '<body style="margin:0;padding:12vh 24px;font:17px/1.6 system-ui,sans-serif;color:#111;background:#fff"><p style="max-width:34em;margin:0 auto">' . h($text) . '</p></body></html>';
    exit;
}

if (is_post()) {
    if (!same_origin()) fail('This form only works on our website.', 403);
    if (rate_limited('agreement_draft', 15, 600)) fail('Too many requests. Wait a minute and try again.', 429);
    $in = body_json();
    $order = is_array($in['order'] ?? null) ? json_encode($in['order'], JSON_UNESCAPED_UNICODE) : '';
    if (!preg_match('/^[0-9a-f]{32}$/', (string) ($in['d'] ?? '')) || $order === '' || strlen($order) > 900000) fail('That could not be opened.', 422); // a signature is up to 700,000
    agreement_drafts_clean();
    if ((int) row("SELECT COUNT(*) AS n FROM private_files WHERE k LIKE 'draft:%'")['n'] >= 100) fail('Many people are doing this right now. Try again in a few minutes.', 503);
    q('INSERT INTO private_files (k, data, updated_at) VALUES (?, ?, ?)', ['draft:' . $in['d'], base64_encode($order), now_utc()]);
    json_out(['ok' => true]);
}

$key = (string) ($_GET['d'] ?? '');
if (!preg_match('/^[0-9a-f]{32}$/', $key)) draft_problem('Press Open the PDF on the order page again.', 404);
if (rate_limited('agreement_draft_open', 60, 600)) draft_problem('That was opened many times in a row. Wait a few minutes and try again.', 429);
// the tab can be a moment faster than the details
for ($i = 0; !($found = row('SELECT data FROM private_files WHERE k = ? AND updated_at >= ?', ['draft:' . $key, agreement_drafts_since()])) && $i < 15; $i++) usleep(400000);
if (!$found) draft_problem('This copy is closed. Go back to the order page and press Open the PDF again.', 404);
try {
    $in = json_decode((string) base64_decode((string) $found['data'], true), true);
    if (!is_array($in)) throw new InvalidArgumentException('Go back to the order page and try again.');
    // the signature isn't there yet: the title alone, as far as it's typed
    $sig = !empty($in['sign']['image']) ? signature_from($in, false) : ['png' => '', 'title' => clean_line(is_string($in['sign']['title'] ?? null) ? $in['sign']['title'] : '', 120)];
    if (isset($in['ref'])) {
        $b = booking_by_ref((string) $in['ref'], (string) ($in['t'] ?? ''));
        if (!$b || !agreement_due($b)) throw new InvalidArgumentException('There is nothing to sign for this booking. Reload its page to see your agreement.');
    } else {
        $priced = price_choices($in);
        $b = agreement_order($in, $priced, checkout_quote($in)['total']);
    }
    $pdf = agreement_draft($b, $sig);
    if ($pdf === null) throw new InvalidArgumentException('Open the document from the order page instead.');
} catch (InvalidArgumentException $e) {
    draft_problem($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('Agreement preview: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    draft_problem('The PDF couldn\'t be made. Try again in a minute.', 500);
}
header('Content-Type: application/pdf');
header('Content-Length: ' . strlen($pdf));
header('Content-Disposition: inline; filename="' . basename(agreement_kind($b)['file']) . '"');
header('Cache-Control: private, no-store');
echo $pdf;
