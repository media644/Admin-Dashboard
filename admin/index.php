<?php
require __DIR__ . '/../app/admin.php';
$me = require_admin();

$today = now_local()->format('Y-m-d');
$n = fn(string $sql, array $a = []) => (int) row($sql, $a)['n'];
$stats = [
    ['Upcoming shoots', $n("SELECT COUNT(*) AS n FROM bookings WHERE day >= ? AND status = 'confirmed'", [$today]), 'bookings.php?when=upcoming&status=confirmed'],
    ['Need your attention', $n("SELECT COUNT(*) AS n FROM bookings WHERE status = 'pending' AND (total_cents IS NULL OR payment_method <> 'card')"), 'bookings.php?status=pending'],
    ['Waiting for payment', $n("SELECT COUNT(*) AS n FROM bookings WHERE status IN ('pending','confirmed','completed') AND payment_status IN ('unpaid','pending','overdue','failed') AND payment_method = 'invoice'"), 'bookings.php?pay=open'],
    ['Overdue invoices', $n("SELECT COUNT(*) AS n FROM invoices WHERE status = 'open' AND due_on < ?", [$today]), 'invoices.php?show=overdue'],
    ['New inquiries', $n("SELECT COUNT(*) AS n FROM inquiries WHERE status = 'new'"), 'inquiries.php'],
];
$upcoming = rows("SELECT * FROM bookings WHERE day >= ? AND status IN ('pending','confirmed') ORDER BY day, start_time LIMIT 12", [$today]);
$recent = rows('SELECT * FROM bookings ORDER BY id DESC LIMIT 8');
$paid30 = (int) (row('SELECT SUM(amount_cents) AS s FROM payments WHERE created_at >= ?', [gmdate('Y-m-d H:i:s', time() - 30 * 86400)])['s'] ?? 0);

admin_head('Dashboard', 'index');
?>
<div class="page-head">
  <h1>Hello<?= $me['name'] ? ', ' . h(first_name($me['name'])) : '' ?></h1>
  <p class="muted"><?= h(now_local()->format('l, F j')) ?>. Paid in the last 30 days: <strong><?= money($paid30) ?></strong></p>
</div>
<?php if (!stripe_on() || (string) cfg('MAIL_TRANSPORT', 'log') === 'log'): ?>
  <div class="card notice">
    <h2>Finish setting up</h2>
    <ul>
      <?php if (!stripe_on()): ?><li>Online card payment is off until the Stripe key is added. Customers can still book: their invoice is made and emailed by itself, and you record payments on the booking.</li><?php endif; ?>
      <?php if ((string) cfg('MAIL_TRANSPORT', 'log') === 'log'): ?><li>Emails are only being saved on the server, not sent. Add the email settings to send them.</li><?php endif; ?>
    </ul>
    <a class="text-link" href="settings.php">Open settings</a>
  </div>
<?php endif; ?>
<ul class="stats">
  <?php foreach ($stats as [$label, $count, $href]): ?>
    <li><a href="<?= h($href) ?>"><strong><?= $count ?></strong><span><?= h($label) ?></span></a></li>
  <?php endforeach; ?>
</ul>
<section class="card">
  <div class="card-head"><h2>Coming up</h2><a class="text-link" href="bookings.php?when=upcoming">All upcoming</a></div>
  <?php if (!$upcoming): ?><p class="muted">No shoots booked yet.</p><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>When</th><th>Service</th><th>Customer</th><th>Where</th><th>Status</th><th>Payment</th></tr></thead>
    <tbody>
    <?php foreach ($upcoming as $b): ?>
      <tr>
        <td><a href="booking.php?id=<?= (int) $b['id'] ?>"><?= h(short_date($b['day'])) ?><br><span class="muted"><?= h(nice_time($b['start_time'])) ?></span></a></td>
        <td><?= h($b['service_name']) ?><br><span class="muted"><?= h($b['package_name'] ?? '') ?></span></td>
        <td><?= h($b['name']) ?><br><span class="muted"><?= h($b['phone']) ?></span></td>
        <td><?= h($b['city']) ?><br><span class="muted"><?= h($b['area_name']) ?></span></td>
        <td><?= badge($b['status']) ?></td>
        <td><?= badge($b['payment_status']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<section class="card">
  <div class="card-head"><h2>Latest bookings</h2><a class="text-link" href="bookings.php">All bookings</a></div>
  <?php if (!$recent): ?><p class="muted">Bookings from the website show up here.</p><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Booking</th><th>Booked</th><th>Customer</th><th>Shoot</th><th>Total</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($recent as $b): ?>
      <tr>
        <td><a href="booking.php?id=<?= (int) $b['id'] ?>"><?= h($b['ref']) ?></a></td>
        <td><?= h(local_stamp($b['created_at'])) ?></td>
        <td><?= h($b['name']) ?></td>
        <td><?= h(short_date($b['day'])) ?></td>
        <td><?= h(money($b['total_cents'] === null ? null : (int) $b['total_cents'])) ?></td>
        <td><?= badge($b['status']) ?> <?= badge($b['payment_status']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php admin_foot();
