<?php
require __DIR__ . '/../app/admin.php';
require_admin();

$status = (string) ($_GET['status'] ?? '');
$pay = (string) ($_GET['pay'] ?? '');
$when = (string) ($_GET['when'] ?? '');
$search = clean($_GET['q'] ?? '', 100);
$where = [];
$args = [];
$today = now_local()->format('Y-m-d');
if (in_array($status, ['pending', 'confirmed', 'completed', 'cancelled'], true)) { $where[] = 'status = ?'; $args[] = $status; }
if ($pay === 'open') { $where[] = "payment_status IN ('unpaid','invoice_sent','failed') AND status <> 'cancelled'"; }
elseif (in_array($pay, ['unpaid', 'invoice_sent', 'paid', 'refunded', 'failed'], true)) { $where[] = 'payment_status = ?'; $args[] = $pay; }
if ($when === 'upcoming') { $where[] = 'day >= ?'; $args[] = $today; }
if ($when === 'past') { $where[] = 'day < ?'; $args[] = $today; }
if ($search !== '') {
    $where[] = '(LOWER(ref) LIKE ? OR LOWER(name) LIKE ? OR LOWER(email) LIKE ? OR LOWER(phone) LIKE ? OR LOWER(street) LIKE ? OR LOWER(city) LIKE ?)';
    array_push($args, ...array_fill(0, 6, '%' . mb_strtolower($search) . '%'));
}
$order = $when === 'upcoming' ? 'day, start_time' : 'day DESC, start_time DESC';
$list = rows('SELECT * FROM bookings' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY $order LIMIT 300", $args);

admin_head('Bookings', 'bookings');
?>
<div class="page-head"><h1>Bookings</h1></div>
<form class="filters card" method="get">
  <?= input('q', $search, 'Search', ['type' => 'search', 'placeholder' => 'Name, email, phone, address or booking number']) ?>
  <?= select('when', $when, 'When', ['' => 'Any time', 'upcoming' => 'Upcoming', 'past' => 'Past']) ?>
  <?= select('status', $status, 'Status', ['' => 'Any status', 'pending' => 'Pending', 'confirmed' => 'Confirmed', 'completed' => 'Completed', 'cancelled' => 'Cancelled']) ?>
  <?= select('pay', $pay, 'Payment', ['' => 'Any payment', 'open' => 'Not paid yet', 'invoice_sent' => 'Invoice sent', 'paid' => 'Paid', 'refunded' => 'Refunded', 'failed' => 'Payment failed']) ?>
  <div class="filter-actions"><button class="btn" type="submit">Show</button><a class="text-link" href="bookings.php">Clear</a></div>
</form>
<section class="card">
  <p class="muted"><?= count($list) ?> booking<?= count($list) === 1 ? '' : 's' ?></p>
  <?php if ($list): ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Shoot</th><th>Booking</th><th>Service</th><th>Customer</th><th>Total</th><th>Status</th><th>Payment</th></tr></thead>
    <tbody>
    <?php foreach ($list as $b): ?>
      <tr>
        <td><a href="booking.php?id=<?= (int) $b['id'] ?>"><?= h(short_date($b['day'])) ?><br><span class="muted"><?= h(nice_time($b['start_time'])) ?></span></a></td>
        <td><a href="booking.php?id=<?= (int) $b['id'] ?>"><?= h($b['ref']) ?></a></td>
        <td><?= h($b['service_name']) ?><br><span class="muted"><?= h($b['package_name'] ?? '') ?></span></td>
        <td><?= h($b['name']) ?><br><span class="muted"><?= h($b['email']) ?></span></td>
        <td><?= h(money($b['total_cents'] === null ? null : (int) $b['total_cents'])) ?></td>
        <td><?= badge($b['status']) ?></td>
        <td><?= badge($b['payment_status']) ?><br><span class="muted"><?= $b['payment_method'] === 'card' ? 'Card' : 'Invoice' ?></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php admin_foot();
