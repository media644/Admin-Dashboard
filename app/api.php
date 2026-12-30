<?php
/* Shared start for files in /api: loads everything and turns errors into JSON. */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/booking.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex');

// The website may live at another address (for example on Vercel, with this system on
// its own address). Browsers may then call the API only from the allowed websites.
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== '' && origin_allowed($origin)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Accept');
    header('Access-Control-Max-Age: 86400');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

set_exception_handler(function (Throwable $e) {
    if ($e instanceof InvalidArgumentException) fail($e->getMessage(), 422);
    error_log('API error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    try { $email = (string) setting('email', 'us'); } catch (Throwable $e2) { $email = 'media@completedroneimagery.com'; }
    fail('Something went wrong on our side. Please try again, or email ' . $email . '.', 500);
});

function need_post(): void
{
    if (!is_post()) fail('Use POST.', 405);
    if (!same_origin()) fail('This form only works on our website.', 403);
}
