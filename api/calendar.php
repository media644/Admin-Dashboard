<?php
/* The bookings for the owner's phone: a private link made on the dashboard's Calendar
   page (?k=...). Without the right key it doesn't exist. */
require __DIR__ . '/../app/api.php';
require_once __DIR__ . '/../app/schedule.php';

if (rate_limited('calendar', 120, 3600)) fail('Too many requests.', 429);
$k = (string) setting_now('calendar_feed');
if ($k === '' || !hash_equals($k, (string) ($_GET['k'] ?? ''))) fail('Not found.', 404);

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: inline; filename="bookings.ics"');
header('Cache-Control: private, no-store');
echo calendar_file();
