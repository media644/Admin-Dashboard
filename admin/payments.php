<?php
/* Payments: what is on its way or needs a look, and everything received. */
require __DIR__ . '/../app/admin.php';
require_admin();

$sum = fn(string $sql, array $a = []) => (int) (row($sql, $a)['s'] ?? 0);
$month_start = now_local()->modify('first day of this month')->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$year_start = now_local()->setDate((int) now_local()->format('Y'), 1, 1)->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$open = rows("SELECT * FROM bookings WHERE status <> 'cancelled' AND payment_status IN ('discuss', 'verifying', 'processing', 'awaiting_transfer', 'deposit_paid', 'failed', 'expired', 'disputed') ORDER BY day, id LIMIT 200");
$on_way = 0;
foreach ($open as $b) if (in_array($b['payment_status'], ['processing', 'awaiting_transfer'], true)) $on_way += booking_due_now($b);
$payments = rows('SELECT p.*, b.ref, b.name, i.number FROM payments p JOIN bookings b ON b.id = p.booking_id LEFT JOIN invoices i ON i.id = p.invoice_id ORDER BY p.id DESC LIMIT 200');
$next = [
    'discuss' => 'Contact the customer about the timeline and the payment, then make the invoice on the order.',
    'verifying' => 'The customer enters the code from the 1 cent deposit first. Not booked until then.',
    'processing' => 'The bank is working on it, up to 4 business days. Don\'t deliver yet.',
    'awaiting_transfer' => 'Waiting for the customer\'s transfer.',
    'deposit_paid' => 'The rest is due before you deliver the media.',
    'failed' => 'The payment didn\'t go through. The customer can pay again with the same link.',
    'expired' => 'The transfer didn\'t arrive in time. Contact the customer or cancel the booking.',
    'disputed' => 'Answer the dispute in Stripe or PayPal.',
];
$next_web = [
    'processing' => 'The bank is working on it, up to 4 business days. Don\'t start the work yet.',
    'deposit_paid' => 'The rest is due before the website goes live. Ask for it on the order when it\'s ready.',
];

admin_head('Payments', 'payments');
?>
<div class="page-head"><h1>Payments</h1><p class="muted">Payments made online are added by themselves. Record checks, cash and other payments on the order.</p></div>
<ul class="money-sum">
  <li><strong><?= h(money($sum('SELECT SUM(amount_cents) AS s FROM payments WHERE created_at >= ?', [$month_start]), true)) ?></strong><span>Received this month</span></li>
  <li><strong><?= h(money($sum('SELECT SUM(amount_cents) AS s FROM payments WHERE created_at >= ?', [$year_start]), true)) ?></strong><span>Received this year</span></li>
  <li><strong><?= h(money($on_way, true)) ?></strong><span>On its way</span></li>
</ul>
<section class="card">
  <h2>On its way or needs a look</h2>
  <?php if (!$open): ?><p class="muted">Nothing is waiting.</p><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Order</th><th>Customer</th><th>How</th><th>Status</th><th>Next</th><th class="num">Still owed</th></tr></thead>
    <tbody>
    <?php foreach ($open as $b): $inv = current_invoice($b); ?>
      <tr>
        <td><a href="booking.php?id=<?= (int) $b['id'] ?>#invoice"><?= h($b['ref']) ?></a></td>
        <td><?= h($b['name']) ?></td>
        <td><?= h(pay_way_label($b['payment_method'])) ?></td>
        <td><?= pay_badge($b) ?></td>
        <td><?= h(is_web($b) && isset($next_web[$b['payment_status']]) ? $next_web[$b['payment_status']] : $next[$b['payment_status']]) ?></td>
        <td class="num"><?= h(money($inv ? invoice_balance($inv) : (int) $b['total_cents'], true)) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<section class="card">
  <h2>Received</h2>
  <?php if (!$payments): ?><p class="muted">Payments show up here once customers pay online or you record one on an order.</p><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Date</th><th>Order</th><th>Invoice</th><th>How</th><th>Reference</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($payments as $p): ?>
      <tr>
        <td><?= h(local_stamp($p['created_at'])) ?></td>
        <td><a href="booking.php?id=<?= (int) $p['booking_id'] ?>#invoice"><?= h($p['ref']) ?></a><br><span class="muted"><?= h($p['name']) ?></span></td>
        <td><?= h((string) ($p['number'] ?? '')) ?></td>
        <td><?= h(ucfirst((string) $p['method'])) ?><?= $p['created_by'] ? '<br><span class="muted">by ' . h($p['created_by']) . '</span>' : '' ?></td>
        <td class="ref"><?= h((string) $p['reference']) ?></td>
        <td class="num"><?= (int) $p['amount_cents'] < 0 ? 'Refund ' : '' ?><?= h(money(abs((int) $p['amount_cents']), true)) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php admin_foot();
