<?php
/* Orders: everything placed on the website, newest first, with what was bought and how
   it's being paid. The same records by shoot day are on bookings.php. */
require __DIR__ . '/../app/admin.php';
require_admin();

$show = (string) ($_GET['show'] ?? '');
$search = clean($_GET['q'] ?? '', 100);
$stage = isset(ORDER_STAGES[$_GET['stage'] ?? '']) ? (string) $_GET['stage'] : '';
stages_refresh();
$tabs = [
    '' => ['All', '1 = 1'],
    'you' => ['Waiting for you', NEEDS_OWNER],
    'unpaid' => ['Not paid in full', "payment_status IN ('" . implode("','", PAY_OPEN) . "') AND status <> 'cancelled'"],
    'paid' => ['Paid', "payment_status = 'paid'"],
    'sign' => ['Waiting for the customer to sign', "status IN ('pending', 'confirmed') AND id IN (SELECT booking_id FROM agreements WHERE status = 'sent')"],
    'back' => ['Refunds and disputes', "payment_status IN ('refunded', 'disputed')"],
    'cancelled' => ['Cancelled', "status = 'cancelled'"],
];
if (!isset($tabs[$show])) $show = '';
$where = ['(' . $tabs[$show][1] . ')'];
$args = [];
if ($search !== '') {
    $where[] = '(LOWER(ref) LIKE ? OR LOWER(name) LIKE ? OR LOWER(company) LIKE ? OR LOWER(email) LIKE ? OR LOWER(phone) LIKE ? OR LOWER(po_number) LIKE ?)';
    array_push($args, ...array_fill(0, 6, '%' . mb_strtolower($search) . '%'));
}
if ($stage !== '') { $where[] = 'stage = ?'; $args[] = $stage; }
$list = rows('SELECT * FROM bookings WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT 300', $args);
$signing = []; // the last agreement of each order in the list
if ($list) {
    $ids = array_map(fn($b) => (int) $b['id'], $list);
    foreach (rows('SELECT ' . AGREEMENT_COLUMNS . ' FROM agreements WHERE booking_id IN (' . implode(',', $ids) . ') ORDER BY id') as $a) $signing[(int) $a['booking_id']] = $a;
}

admin_head('Orders', 'orders');
?>
<div class="page-head"><h1>Orders</h1><p class="muted">Every order from the website, newest first. Open one to see its price, invoice and payments.</p></div>
<?= filter_tabs('orders.php', 'show', $show, array_map(fn($t) => $t[0], $tabs), ['q' => $search, 'stage' => $stage]) ?>
<form class="search card" method="get" role="search">
  <?php if ($show !== ''): ?><input type="hidden" name="show" value="<?= h($show) ?>"><?php endif; ?>
  <?= input('q', $search, 'Search orders', ['type' => 'search', 'placeholder' => 'Order number, name, company, email, phone or PO number']) ?>
  <?= select('stage', $stage, 'Order status', ['' => 'Any status'] + ORDER_STAGES) ?>
  <div class="filter-actions"><button class="btn" type="submit">Search</button><?php if ($search !== '' || $stage !== ''): ?><a class="text-link" href="orders.php<?= $show !== '' ? '?show=' . h($show) : '' ?>">Clear</a><?php endif; ?></div>
</form>
<section class="card">
  <p class="muted"><?= count($list) ?> order<?= count($list) === 1 ? '' : 's' ?></p>
  <?php if ($list): ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Order</th><th>Ordered</th><th>Customer</th><th>Service</th><th class="num">Total</th><th>Payment</th><th>Agreement</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($list as $b): ?>
      <tr>
        <td><a href="booking.php?id=<?= (int) $b['id'] ?>"><?= h($b['ref']) ?></a></td>
        <td><?= h(local_stamp($b['created_at'])) ?></td>
        <td><?= h($b['name']) ?><br><span class="muted"><?= h($b['company'] ?: $b['email']) ?></span></td>
        <td><?= h($b['service_name']) ?><br><span class="muted"><?= h($b['package_name'] ?? '') ?></span></td>
        <td class="num"><?= $b['total_cents'] === null ? '<strong>Set the price</strong>' : h(money((int) $b['total_cents'], true)) ?></td>
        <td><?= ($b['terms_status'] ?? '') === 'requested' ? '<span class="badge badge-new">Asks for Net 30</span>' : pay_badge($b) ?><br><span class="muted"><?= h(pay_way_label($b['payment_method'])) ?><?= is_deposit($b) ? kind_word($b, ', deposit', ', first payment') : '' ?></span></td>
        <td><?= isset($signing[(int) $b['id']]) ? agreement_badge($b, $signing[(int) $b['id']]) : ($b['status'] === 'cancelled' ? '' : badge('agreement-none', 'Not signed')) ?></td>
        <td><?= stage_badge($b) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php else: ?><p class="muted">Nothing here.</p><?php endif; ?>
</section>
<?php admin_foot();
