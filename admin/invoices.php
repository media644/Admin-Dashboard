<?php
/* Every invoice, and what is owed and overdue. Payments are on payments.php. */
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
$status = isset(INVOICE_STATUSES[$_GET['status'] ?? '']) ? (string) $_GET['status'] : '';
$list = rows('SELECT i.*, b.ref, b.status AS booking_status FROM invoices i JOIN bookings b ON b.id = i.booking_id WHERE ' . implode(' AND ', $where) . ' ORDER BY i.id DESC LIMIT 300', $args);
if ($status !== '') $list = array_values(array_filter($list, fn($i) => invoice_status($i) === $status));

$sum = fn(string $sql, array $a = []) => (int) (row($sql, $a)['s'] ?? 0);
$owed = $sum("SELECT SUM(total_cents - paid_cents) AS s FROM invoices WHERE status = 'open'");
$late = $sum("SELECT SUM(total_cents - paid_cents) AS s FROM invoices WHERE status = 'open' AND due_on < ?", [$today]);
$late_n = (int) row("SELECT COUNT(*) AS n FROM invoices WHERE status = 'open' AND due_on < ?", [$today])['n'];
$month_start = now_local()->modify('first day of this month')->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$received = $sum('SELECT SUM(amount_cents) AS s FROM payments WHERE created_at >= ?', [$month_start]);

admin_head('Invoices', 'invoices');
?>
<div class="page-head"><h1>Invoices</h1><p class="muted">Each order with a price gets an invoice. Open one to send it again, send a reminder, or record a payment.</p></div>
<ul class="money-sum">
  <li><strong><?= h(money($owed, true)) ?></strong><span>Waiting to be paid</span></li>
  <li class="<?= $late ? 'is-late' : '' ?>"><strong><?= h(money($late, true)) ?></strong><span>Overdue, <?= $late_n ?> invoice<?= $late_n === 1 ? '' : 's' ?></span></li>
  <li><strong><?= h(money($received, true)) ?></strong><span>Received this month</span></li>
</ul>
<?= filter_tabs('invoices.php', 'show', $show, ['' => 'All', 'owed' => 'Waiting to be paid', 'overdue' => 'Overdue', 'paid' => 'Paid', 'void' => 'Cancelled'], ['q' => $search]) ?>
<form class="search card" method="get" role="search">
  <?php if ($show !== ''): ?><input type="hidden" name="show" value="<?= h($show) ?>"><?php endif; ?>
  <?= input('q', $search, 'Search invoices', ['type' => 'search', 'placeholder' => 'Invoice or order number, name or email']) ?>
  <?= select('status', $status, 'Status', ['' => 'Any status'] + INVOICE_STATUSES) ?>
  <div class="filter-actions"><button class="btn" type="submit">Search</button><?php if ($search !== '' || $status !== ''): ?><a class="text-link" href="invoices.php">Clear</a><?php endif; ?></div>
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
        <td><?= badge('invoice-' . invoice_status($i), INVOICE_STATUSES[invoice_status($i)]) ?></td>
        <td><a class="text-link" href="invoice.php?id=<?= (int) $i['id'] ?>" target="_blank" rel="noopener">Open</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php else: ?><p class="muted">No invoices here yet. Invoices are made when a customer books with a price, or when you send one from a booking.</p><?php endif; ?>
</section>
<?php admin_foot();
