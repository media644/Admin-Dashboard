<?php
/* Every invoice, what is owed and overdue, and the payments received. */
require __DIR__ . '/../app/admin.php';
require_admin();
sync_overdue();

$show = (string) ($_GET['show'] ?? '');
$search = clean($_GET['q'] ?? '', 100);
$today = now_local()->format('Y-m-d');
$where = [];
$args = [];
if ($show === 'owed') { $where[] = "i.status = 'open'"; }
elseif ($show === 'overdue') { $where[] = "i.status = 'open' AND i.due_on < ?"; $args[] = $today; }
elseif ($show === 'paid') { $where[] = "i.status = 'paid'"; }
elseif ($show === 'void') { $where[] = "i.status = 'void'"; }
else { $where[] = "i.status <> 'void'"; }
if ($search !== '') {
    $where[] = '(LOWER(i.number) LIKE ? OR LOWER(b.ref) LIKE ? OR LOWER(i.bill_name) LIKE ? OR LOWER(i.bill_email) LIKE ?)';
    array_push($args, ...array_fill(0, 4, '%' . mb_strtolower($search) . '%'));
}
$list = rows('SELECT i.*, b.ref, b.status AS booking_status FROM invoices i JOIN bookings b ON b.id = i.booking_id WHERE ' . implode(' AND ', $where) . ' ORDER BY i.id DESC LIMIT 300', $args);

$sum = fn(string $sql, array $a = []) => (int) (row($sql, $a)['s'] ?? 0);
$owed = $sum("SELECT SUM(total_cents - paid_cents) AS s FROM invoices WHERE status = 'open'");
$late = $sum("SELECT SUM(total_cents - paid_cents) AS s FROM invoices WHERE status = 'open' AND due_on < ?", [$today]);
$late_n = (int) row("SELECT COUNT(*) AS n FROM invoices WHERE status = 'open' AND due_on < ?", [$today])['n'];
$month_start = now_local()->modify('first day of this month')->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$received = $sum('SELECT SUM(amount_cents) AS s FROM payments WHERE created_at >= ?', [$month_start]);
$payments = rows('SELECT p.*, b.ref, b.name, i.number FROM payments p JOIN bookings b ON b.id = p.booking_id LEFT JOIN invoices i ON i.id = p.invoice_id ORDER BY p.id DESC LIMIT 50');

admin_head('Invoices', 'invoices');
?>
<div class="page-head"><h1>Invoices</h1><p class="muted">Each booking with a price gets an invoice. Open a booking to send its invoice, a reminder, or record a payment.</p></div>
<ul class="money-sum">
  <li><strong><?= h(money($owed, true)) ?></strong><span>Waiting to be paid</span></li>
  <li class="<?= $late ? 'is-late' : '' ?>"><strong><?= h(money($late, true)) ?></strong><span>Overdue, <?= $late_n ?> invoice<?= $late_n === 1 ? '' : 's' ?></span></li>
  <li><strong><?= h(money($received, true)) ?></strong><span>Received this month</span></li>
</ul>
<form class="filters card" method="get">
  <?= input('q', $search, 'Search', ['type' => 'search', 'placeholder' => 'Invoice or booking number, name or email']) ?>
  <?= select('show', $show, 'Show', ['' => 'All current invoices', 'owed' => 'Waiting to be paid', 'overdue' => 'Overdue', 'paid' => 'Paid', 'void' => 'Replaced']) ?>
  <div class="filter-actions"><button class="btn" type="submit">Show</button><a class="text-link" href="invoices.php">Clear</a></div>
</form>
<section class="card">
  <p class="muted"><?= count($list) ?> invoice<?= count($list) === 1 ? '' : 's' ?></p>
  <?php if ($list): ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Invoice</th><th>Customer</th><th>Issued</th><th>Due</th><th class="num">Total</th><th class="num">Owed</th><th>Status</th><th>PDF</th></tr></thead>
    <tbody>
    <?php foreach ($list as $i): ?>
      <tr>
        <td><a href="booking.php?id=<?= (int) $i['booking_id'] ?>#invoice"><?= h($i['number']) ?></a><br><span class="muted"><?= h($i['ref']) ?></span></td>
        <td><?= h($i['bill_name']) ?><br><span class="muted"><?= h($i['bill_email']) ?></span></td>
        <td><?= h(short_day($i['issued_on'])) ?></td>
        <td><?= $i['status'] === 'paid' ? '<span class="muted">Paid ' . h(local_day_of($i['paid_at'])) . '</span>' : h(short_day($i['due_on'])) ?></td>
        <td class="num"><?= h(money((int) $i['total_cents'], true)) ?></td>
        <td class="num"><?= h(money(invoice_balance($i), true)) ?></td>
        <td><?= badge(invoice_state($i)) ?></td>
        <td><a class="text-link" href="invoice.php?id=<?= (int) $i['id'] ?>" target="_blank" rel="noopener">Open</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php else: ?><p class="muted">No invoices here yet. Invoices are made when a customer books with a price, or when you send one from a booking.</p><?php endif; ?>
</section>
<section class="card">
  <h2>Latest payments</h2>
  <?php if (!$payments): ?><p class="muted">Payments show up here once customers pay online or you record one on a booking.</p><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Date</th><th>Booking</th><th>Invoice</th><th>How</th><th>Reference</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($payments as $p): ?>
      <tr>
        <td><?= h(local_stamp($p['created_at'])) ?></td>
        <td><a href="booking.php?id=<?= (int) $p['booking_id'] ?>#invoice"><?= h($p['ref']) ?></a><br><span class="muted"><?= h($p['name']) ?></span></td>
        <td><?= h((string) ($p['number'] ?? '')) ?></td>
        <td><?= h(ucfirst((string) $p['method'])) ?><?= $p['created_by'] ? '<br><span class="muted">by ' . h($p['created_by']) . '</span>' : '' ?></td>
        <td><?= h((string) $p['reference']) ?></td>
        <td class="num"><?= (int) $p['amount_cents'] < 0 ? 'Refund ' : '' ?><?= h(money(abs((int) $p['amount_cents']), true)) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php admin_foot();
