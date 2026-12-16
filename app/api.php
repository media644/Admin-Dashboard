<?php
/* Shared start for files in /api: loads everything and turns errors into JSON. */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/booking.php';

header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');

set_exception_handler(function (Throwable $e) {
    if ($e instanceof InvalidArgumentException) fail($e->getMessage(), 422);
    error_log('API error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    fail('Something went wrong on our side. Please try again, or email ' . setting('email', 'us') . '.', 500);
});

function need_post(): void
{
    if (!is_post()) fail('Use POST.', 405);
    if (!same_origin()) fail('This form only works on our website.', 403);
}
