<?php
/* Open start times and booked hours for a month: ?service=slug&package=id&size=0&month=YYYY-MM
   Each package has its own start times and calendar block, some for each property size. */
require __DIR__ . '/../app/api.php';

if (rate_limited('slots', 240, 600)) fail('Too many requests. Wait a minute and try again.', 429);

$service = service_row((string) ($_GET['service'] ?? ''));
if (!$service) fail('Choose a service.', 422);
// a service without a date (is_timed) is only asked for by the website from before December
// 31, 2026: it gets the general start times
if (is_web($service)) fail('This service is ordered without a date. We plan it with you.', 422);
$package = null;
if (!empty($_GET['package'])) {
    $package = row('SELECT p.* FROM packages p JOIN categories c ON c.id = p.category_id
              WHERE p.id = ? AND p.active = 1 AND c.service_id = ?', [(int) $_GET['package'], $service['id']]);
    if (!$package) fail('Choose a package.', 422);
}

$month = (string) ($_GET['month'] ?? '') ?: now_local()->format('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) fail('Choose a month.', 422);
$thisMonth = now_local()->format('Y-m');
$last = now_local()->modify('+' . max(1, (int) setting('window_days', '90')) . ' days')->format('Y-m');
$size = filter_var($_GET['size'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
$slot = slot_of($service, $package, is_int($size) ? $size : null);
try { release_stale_holds(); } catch (Throwable $e) { error_log('Stale holds: ' . $e->getMessage()); } // times of payments that were never finished
$open = ($month < $thisMonth || $month > $last) ? ['days' => [], 'busy' => []] : open_month($month, $slot);

json_out(['ok' => true, 'month' => $month, 'first' => $thisMonth, 'last' => $last, 'days' => (object) $open['days'],
    'busy' => (object) $open['busy'], 'hours' => slot_hours($slot), 'minutes' => min(WHOLE_DAY, kept_minutes($slot))]);
