<?php
/* Bookings: the shoots by day, soonest first. */
require __DIR__ . '/../app/admin.php';
require_admin();

$when = (string) ($_GET['when'] ?? 'upcoming');
$status = (string) ($_GET['status'] ?? '');
$search = clean($_GET['q'] ?? '', 100);
$today = now_local()->format('Y-m-d');
$where = [];
$args = [];
if (!in_array($when, ['upcoming', 'past', 'all'], true)) $when = 'upcoming';
// orders without a date yet come first, until they're done
if ($when === 'upcoming') { $where[] = "(day >= ? OR (day = '' AND status IN ('pending', 'confirmed')))"; $args[] = $today; }
if ($when === 'past') { $where[] = "day < ? AND (day <> '' OR status = 'completed')"; $args[] = $today; }
if (in_array($status, ['pending', 'confirmed', 'completed', 'cancelled'], true)) { $where[] = 'status = ?'; $args[] = $status; }
elseif ($when === 'upcoming') $where[] = "status <> 'cancelled'";
if ($search !== '') {
    $where[] = '(LOWER(ref) LIKE ? OR LOWER(name) LIKE ? OR LOWER(email) LIKE ? OR LOWER(phone) LIKE ? OR LOWER(street) LIKE ? OR LOWER(city) LIKE ?)';
    array_push($args, ...array_fill(0, 6, '%' . mb_strtolower($search) . '%'));
}
$order = $when === 'upcoming' ? 'day, start_time' : 'day DESC, start_time DESC';
$list = rows('SELECT * FROM bookings' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY $order LIMIT 300", $args);
$days = [];
foreach ($list as $b) $days[$b['day']][] = $b;

admin_head('Bookings', 'bookings');
?>
<div class="page-head"><h1>Bookings</h1><p class="muted">Your shoots and website meetings by day, in <?= h(business_tz()->getName() === 'America/New_York' ? 'Eastern Time' : business_tz()->getName()) ?>. Customers and you get a reminder 24 hours and 1 hour before each one. <a class="text-link" href="calendar.php">Open the calendar</a></p></div>
<?= filter_tabs('bookings.php', 'when', $when, ['upcoming' => 'Upcoming', 'past' => 'Past', 'all' => 'All'], ['q' => $search, 'status' => $status]) ?>
<form class="search card" method="get" role="search">
  <input type="hidden" name="when" value="<?= h($when) ?>">
  <?= input('q', $search, 'Search bookings', ['type' => 'search', 'placeholder' => 'Name, email, phone, address or booking number']) ?>
  <?= select('status', $status, 'Status', ['' => 'Any status', 'pending' => 'Not confirmed yet', 'confirmed' => 'Confirmed', 'completed' => 'Completed', 'cancelled' => 'Cancelled']) ?>
  <div class="filter-actions"><button class="btn" type="submit">Show</button><?php if ($search !== '' || $status !== ''): ?><a class="text-link" href="bookings.php?when=<?= h($when) ?>">Clear</a><?php endif; ?></div>
</form>
<?php if (!$days): ?><section class="card"><p class="muted"><?= $when === 'upcoming' ? 'No upcoming bookings.' : 'Nothing here.' ?></p></section><?php endif; ?>
<?php foreach ($days as $day => $of_day): ?>
  <section class="card day">
    <h2><?= $day === '' ? 'No date yet' : h(nice_date($day)) ?><?= $day === $today ? ' <span class="badge badge-new">Today</span>' : '' ?></h2>
    <?php if ($day === ''): ?><p class="muted">Plan these with the customer, then add the date on the order.</p><?php endif; ?>
    <ul class="agenda">
      <?php foreach ($of_day as $b): ?>
        <li><a href="booking.php?id=<?= (int) $b['id'] ?>">
          <span class="agenda-day"><?php if (!has_day($b)): ?><strong>To plan</strong><?php else: ?><strong><?= h(nice_time($b['start_time'])) ?></strong><?= h(nice_time(sprintf('%02d:%02d', intdiv(min(1439, minutes($b['start_time']) + (int) $b['duration_minutes']), 60), min(1439, minutes($b['start_time']) + (int) $b['duration_minutes']) % 60))) ?><?php endif; ?></span>
          <span class="agenda-what"><strong><?= h($b['service_name']) ?><?= $b['package_name'] ? ', ' . h($b['package_name']) : '' ?><?= is_web($b) && has_day($b) ? ', first meeting' : '' ?></strong><span class="muted"><?= h($b['name']) ?>, <?= h($b['phone']) ?>. <?= h($b['street']) ?>, <?= h($b['city']) ?></span></span>
          <span class="agenda-state"><?= badge($b['status'], $b['status'] === 'pending' ? 'Not confirmed' : null) ?> <?= pay_badge($b) ?></span></a></li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endforeach; ?>
<?php admin_foot();
