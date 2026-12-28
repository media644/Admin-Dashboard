<?php
/* Open start times for a month: ?service=slug&package=id&month=YYYY-MM */
require __DIR__ . '/../app/api.php';

if (rate_limited('slots', 240, 600)) fail('Too many requests. Wait a minute and try again.', 429);

$service = service_row((string) ($_GET['service'] ?? ''));
if (!$service) fail('Choose a service.', 422);
$duration = (int) $service['duration_minutes'];
if (!empty($_GET['package'])) {
    $p = row('SELECT p.duration_minutes FROM packages p JOIN categories c ON c.id = p.category_id
              WHERE p.id = ? AND p.active = 1 AND c.service_id = ?', [(int) $_GET['package'], $service['id']]);
    if (!$p) fail('Choose a package.', 422);
    if ($p['duration_minutes']) $duration = (int) $p['duration_minutes'];
}

$month = (string) ($_GET['month'] ?? '') ?: now_local()->format('Y-m');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) fail('Choose a month.', 422);
$thisMonth = now_local()->format('Y-m');
$last = now_local()->modify('+' . max(1, (int) setting('window_days', '90')) . ' days')->format('Y-m');
$days = ($month < $thisMonth || $month > $last) ? [] : open_month($month, max(30, $duration));

json_out(['ok' => true, 'month' => $month, 'first' => $thisMonth, 'last' => $last, 'days' => (object) $days]);
