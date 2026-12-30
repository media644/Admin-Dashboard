<?php
/* Overview: what needs doing, what's new, the next shoots and the latest orders. */
require __DIR__ . '/../app/admin.php';
require_once __DIR__ . '/../app/schedule.php';
$me = require_admin();

$today = now_local()->format('Y-m-d');
$n = fn(string $sql, array $a = []) => (int) row($sql, $a)['n'];
$owed = (int) (row("SELECT SUM(total_cents - paid_cents) AS s FROM invoices WHERE status = 'open'")['s'] ?? 0);
$month = now_local()->modify('first day of this month')->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$paid = (int) (row('SELECT SUM(amount_cents) AS s FROM payments WHERE created_at >= ?', [$month])['s'] ?? 0);
$whole = fn(int $cents) => '$' . number_format((int) round($cents / 100)); // whole dollars fit the tiles
$stats = [
    ['Orders waiting for you', $n('SELECT COUNT(*) AS n FROM bookings WHERE ' . NEEDS_OWNER), 'orders.php?show=you'],
    ['Upcoming bookings', $n("SELECT COUNT(*) AS n FROM bookings WHERE (day >= ? OR day = '') AND status IN ('pending', 'confirmed')", [$today]), 'bookings.php'],
    ['New messages', $n("SELECT COUNT(*) AS n FROM inquiries WHERE status = 'new'"), 'inquiries.php'],
    ['Agreements to sign', $n("SELECT COUNT(*) AS n FROM agreements a JOIN bookings b ON b.id = a.booking_id WHERE a.status = 'sent' AND b.status IN ('pending', 'confirmed')"), 'orders.php?show=sign'],
    ['Still owed on invoices', $whole($owed), 'invoices.php?show=owed'],
    ['Received this month', $whole($paid), 'payments.php'],
];
$upcoming = rows("SELECT * FROM bookings WHERE day >= ? AND status IN ('pending','confirmed') ORDER BY day, start_time LIMIT 6", [$today]);
$end = now_local()->modify('+6 days')->format('Y-m-d');
$week = schedule_days($today, $end);
$off = array_column(rows('SELECT day FROM blocked_dates WHERE day >= ? AND day <= ?', [$today, $end]), 'day');
$open = hours();
$undated = $n("SELECT COUNT(*) AS n FROM bookings WHERE day = '' AND status IN ('pending', 'confirmed')");
$recent = rows('SELECT * FROM bookings ORDER BY id DESC LIMIT 8');
$news = rows('SELECT * FROM alerts WHERE read_at IS NULL ORDER BY id DESC LIMIT 6');

// a login named after the business has no first name to greet
$hello = $me['name'] && strcasecmp(first_name($me['name']), first_name(setting('business_name', ''))) !== 0 ? ', ' . first_name($me['name']) : '';

admin_head('Overview', 'index');
?>
<div class="page-head">
  <h1>Hello<?= h($hello) ?></h1>
  <p class="muted"><?= h(now_local()->format('l, F j')) ?></p>
</div>
<?php if (!stripe_on()): ?>
  <div class="card notice">
    <h2>Online payment is off</h2>
    <p>Card and bank payments start working once the Stripe keys are added. Until then customers can still order. Contact them to take the payment, then record it on the order.</p>
    <a class="text-link" href="golive.php">See what's left before you go live</a>
  </div>
<?php endif; ?>
<ul class="stats">
  <?php foreach ($stats as [$label, $count, $href]): ?>
    <li><a href="<?= h($href) ?>"><strong><?= h((string) $count) ?></strong><span><?= h($label) ?></span></a></li>
  <?php endforeach; ?>
</ul>
<section class="card">
  <div class="card-head"><h2>The next 7 days</h2><a class="text-link" href="calendar.php">Calendar</a></div>
  <ul class="week">
    <?php for ($i = 0; $i < 7; $i++): $x = now_local()->modify("+$i days"); $k = $x->format('Y-m-d'); $list = $week[$k] ?? []; ?>
      <li><a href="calendar.php?day=<?= $k ?>#day"<?= $list ? ' class="is-busy"' : '' ?>><span><?= $i === 0 ? 'Today' : h($x->format('D')) ?></span><strong><?= $x->format('j') ?></strong>
        <span><?= $list ? count($list) . (count($list) === 1 ? ' booking' : ' bookings') . '<br> from ' . h(nice_time($list[0]['start_time'])) : (in_array($k, $off, true) ? 'Day off' : ($open[(int) $x->format('w')] ? 'Free' : 'Closed')) ?></span></a></li>
    <?php endfor; ?>
  </ul>
  <?php if (!empty($week[$today])): ?><h3>Today's schedule</h3><?= schedule_list($week[$today]) ?><?php endif; ?>
</section>
<div class="split">
  <section class="card">
    <div class="card-head"><h2>Coming up</h2><a class="text-link" href="bookings.php">All bookings</a></div>
    <?php if ($undated): ?><p class="muted"><a class="text-link" href="bookings.php"><?= $undated ?> order<?= $undated === 1 ? '' : 's' ?> without a date</a> to plan with the customer.</p><?php endif; ?>
    <?php if (!$upcoming): ?><?php if (!$undated): ?><p class="muted">Nothing booked yet.</p><?php endif; ?><?php else: ?>
    <ul class="agenda">
      <?php foreach ($upcoming as $b): $d = DateTimeImmutable::createFromFormat('!Y-m-d', $b['day']); ?>
        <li><a href="booking.php?id=<?= (int) $b['id'] ?>">
          <span class="agenda-day"><strong><?= h($d->format('j')) ?></strong><?= h($d->format('M')) ?></span>
          <span class="agenda-what"><strong><?= h($b['service_name']) ?><?= is_web($b) ? ', first meeting' : '' ?></strong><span class="muted"><?= h($d->format('l')) ?>, <?= h(nice_time($b['start_time'])) ?>. <?= h($b['name']) ?>, <?= h($b['city']) ?></span></span>
          <span class="agenda-state"><?= badge($b['status'], $b['status'] === 'pending' ? 'Not confirmed' : null) ?> <?= pay_badge($b) ?></span></a></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </section>
  <section class="card">
    <div class="card-head"><h2>What's new</h2><a class="text-link" href="notifications.php">All notifications</a></div>
    <?php if (!$news): ?><p class="muted">You're up to date.</p><?php else: ?>
    <ul class="alerts">
      <?php foreach ($news as $a): ?>
        <li class="is-new"><a href="notifications.php?open=<?= (int) $a['id'] ?>"><strong><?= h($a['title']) ?></strong><time><?= h(local_stamp($a['created_at'])) ?></time></a></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </section>
</div>
<section class="card">
  <div class="card-head"><h2>Latest orders</h2><a class="text-link" href="orders.php">All orders</a></div>
  <?php if (!$recent): ?><p class="muted">Orders from the website show up here.</p><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Order</th><th>Ordered</th><th>Customer</th><th>Service</th><th class="num">Total</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($recent as $b): ?>
      <tr>
        <td><a href="booking.php?id=<?= (int) $b['id'] ?>"><?= h($b['ref']) ?></a></td>
        <td><?= h(local_stamp($b['created_at'])) ?></td>
        <td><?= h($b['name']) ?></td>
        <td><?= h($b['service_name']) ?></td>
        <td class="num"><?= h(money($b['total_cents'] === null ? null : (int) $b['total_cents'])) ?></td>
        <td><?= stage_badge($b) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php admin_foot();
