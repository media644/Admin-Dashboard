<?php
/* Analytics: money received, orders, services, days, cities and customers, from the orders
   and payments saved here. */
require __DIR__ . '/../app/admin.php';
require_admin();

$periods = ['month' => 'This month', 'year' => 'This year', '12' => 'Last 12 months', 'all' => 'All time'];
$period = (string) ($_GET['period'] ?? '12');
if (!isset($periods[$period])) $period = '12';
$from = report_from($period);

$now = now_local();
$n = fn(string $sql, array $a = []) => (int) (row($sql, $a)['n'] ?? 0);
$orders = rows("SELECT id, email, service_name, city, day, start_time, status, total_cents, created_at FROM bookings WHERE created_at >= ? AND status <> 'cancelled' ORDER BY id", [$from]);
$cancelled = $n("SELECT COUNT(*) AS n FROM bookings WHERE created_at >= ? AND status = 'cancelled'", [$from]);
$payments = rows('SELECT amount_cents, method, created_at FROM payments WHERE created_at >= ?', [$from]);
$received = array_sum(array_map(fn($p) => (int) $p['amount_cents'], $payments));
$owed = $n("SELECT SUM(total_cents - paid_cents) AS n FROM invoices WHERE status = 'open'");
$priced = array_filter($orders, fn($b) => $b['total_cents'] !== null);
$average = $priced ? (int) round(array_sum(array_map(fn($b) => (int) $b['total_cents'], $priced)) / count($priced)) : null;
$people = array_unique(array_map(fn($b) => strtolower($b['email']), $orders));
$back = 0; // customers who had ordered before
foreach (rows("SELECT LOWER(email) AS e, COUNT(*) AS n FROM bookings WHERE status <> 'cancelled' GROUP BY LOWER(email)") as $r) if ((int) $r['n'] > 1 && in_array($r['e'], $people, true)) $back++;

// the last twelve months, whatever the period
$start = $now->modify('first day of this month')->setTime(0, 0)->modify('-11 months');
$months = [];
for ($i = 0; $i < 12; $i++) $months[$start->modify("+$i months")->format('Y-m')] = ['money' => 0, 'orders' => 0];
$since = $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$ym = fn(string $utc) => (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(business_tz())->format('Y-m');
foreach (rows('SELECT amount_cents, created_at FROM payments WHERE created_at >= ?', [$since]) as $p) if (isset($months[$ym($p['created_at'])])) $months[$ym($p['created_at'])]['money'] += (int) $p['amount_cents'];
foreach (rows("SELECT created_at FROM bookings WHERE created_at >= ? AND status <> 'cancelled'", [$since]) as $b) if (isset($months[$ym($b['created_at'])])) $months[$ym($b['created_at'])]['orders']++;

$group = function (array $list, callable $key, ?callable $sum = null): array {
    $out = [];
    foreach ($list as $x) {
        $k = $key($x);
        if ($k === '') continue;
        $out[$k] ??= ['n' => 0, 'cents' => 0];
        $out[$k]['n']++;
        if ($sum) $out[$k]['cents'] += $sum($x);
    }
    return $out;
};
$services = $group($orders, fn($b) => $b['service_name'], fn($b) => (int) $b['total_cents']);
uasort($services, fn($a, $b) => [$b['cents'], $b['n']] <=> [$a['cents'], $a['n']]);
$cities = $group($orders, fn($b) => ucwords(strtolower(trim($b['city']))));
uasort($cities, fn($a, $b) => $b['n'] <=> $a['n']);
$ways = $group(array_filter($payments, fn($p) => (int) $p['amount_cents'] > 0), fn($p) => ucfirst(trim((string) $p['method'])), fn($p) => (int) $p['amount_cents']);
uasort($ways, fn($a, $b) => $b['cents'] <=> $a['cents']);
$week = array_fill_keys(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'], ['n' => 0, 'cents' => 0]);
foreach ($orders as $b) if ($b['day'] !== '') $week[(new DateTimeImmutable($b['day']))->format('l')]['n']++;
$shoots = array_sum(array_column($week, 'n'));

/* Twelve bars, one for each month. The highest and the last one that isn't empty carry
   their number; the others show it when pointed at, and in the table. */
$bars = function (string $what, callable $say) use ($months): string {
    $vals = array_map(fn($m) => max(0, $m[$what]), $months);
    $max = max($vals) ?: 1;
    $top = array_search(max($vals), $vals, true);
    $last = array_key_last(array_filter($vals)) ?? '';
    $out = '<ol class="months">';
    foreach ($months as $k => $m) {
        $d = DateTimeImmutable::createFromFormat('!Y-m', $k);
        $h = $vals[$k] ? max(4, (int) round(128 * $vals[$k] / $max)) : 0;
        $out .= '<li title="' . h($d->format('F Y') . ': ' . $say($m[$what])) . '"><span class="months-n">' . ($vals[$k] && ($k === $top || $k === $last) ? h($say($m[$what], true)) : '') . '</span>'
            . '<svg width="100%" height="' . ($h ?: 2) . '" aria-hidden="true"><rect x="14%" width="72%" height="' . ($h ? $h + 6 : 2) . '" rx="' . ($h ? 5 : 1) . '"' . ($h ? '' : ' class="is-none"') . '/></svg><span class="months-name">' . h($d->format('M')) . '</span></li>';
    }
    return $out . '</ol>';
};
$cash = function (int $cents, bool $short = false): string {
    if (!$short) return money($cents);
    $d = $cents / 100;
    return $d >= 10000 ? '$' . round($d / 1000) . 'k' : ($d >= 1000 ? '$' . rtrim(rtrim(number_format($d / 1000, 1), '0'), '.') . 'k' : '$' . number_format($d));
};
$rows_of = function (array $list, callable $size, callable $say, int $most = 9): string {
    $list = array_slice($list, 0, $most, true);
    $max = max(array_map($size, $list) ?: [1]) ?: 1;
    $out = '<ul class="bars">';
    foreach ($list as $name => $x) {
        $w = round(100 * max(0, $size($x)) / $max, 1);
        $out .= '<li><span>' . h((string) $name) . '</span><span class="bars-n">' . h($say($x)) . '</span><svg width="100%" height="10" aria-hidden="true"><rect class="is-back" width="100%" height="10" rx="5"/>' . ($w > 0 ? '<rect width="' . max(2, $w) . '%" height="10" rx="5"/>' : '') . '</svg></li>';
    }
    return $out . '</ul>';
};
$whole = fn(int $c) => ($c < 0 ? '-$' : '$') . number_format((int) round(abs($c) / 100)); // whole dollars fit the tiles
$many = fn(int $k, string $one, string $more) => $k . ' ' . ($k === 1 ? $one : $more);

admin_head('Analytics', 'analytics');
?>
<div class="page-head"><h1>Analytics</h1><p class="muted">Worked out from the orders and payments saved here. Cancelled orders don't count.</p></div>
<?= filter_tabs('analytics.php', 'period', $period, $periods) ?>
<ul class="stats is-report">
  <li><div><strong><?= h($whole($received)) ?></strong><span>Received</span></div></li>
  <li><div><strong><?= count($orders) ?></strong><span><?= count($orders) === 1 ? 'Order' : 'Orders' ?><?= $cancelled ? ', and ' . $cancelled . ' cancelled' : '' ?></span></div></li>
  <li><div><strong><?= $average === null ? '$0' : h($whole($average)) ?></strong><span>Average order</span></div></li>
  <li><div><strong><?= count($people) ?></strong><span><?= count($people) === 1 ? 'Customer' : 'Customers' ?><?= $back ? ', ' . $back . ' ordered more than once' : '' ?></span></div></li>
  <li><div><strong><?= h($whole($owed)) ?></strong><span>Still owed today</span></div></li>
</ul>
<div class="cols">
  <section class="card"><h2>Money received, by month</h2><?= $bars('money', $cash) ?></section>
  <section class="card"><h2>Orders, by month</h2><?= $bars('orders', fn(int $k, bool $short = false) => $short ? (string) $k : $many($k, 'order', 'orders')) ?></section>
</div>
<?php if (!$orders): ?><section class="card"><p class="muted">No orders in this time. As soon as customers order, you see here which services, days and cities do best.</p></section>
<?php else: ?>
<div class="cols">
  <section class="card"><h2>Services</h2><?= $rows_of($services, fn($x) => $x['cents'] ?: $x['n'], fn($x) => $many($x['n'], 'order', 'orders') . ($x['cents'] ? ', ' . money($x['cents']) : '')) ?></section>
  <section class="card"><h2>Days your customers choose</h2><?php if ($shoots): ?><?= $rows_of($week, fn($x) => $x['n'], fn($x) => (string) $x['n']) ?><?php else: ?><p class="muted">No bookings with a date yet.</p><?php endif; ?></section>
  <section class="card"><h2>Cities</h2><?= $rows_of($cities, fn($x) => $x['n'], fn($x) => $many($x['n'], 'order', 'orders'), 7) ?></section>
  <section class="card"><h2>How they paid</h2><?php if ($ways): ?><?= $rows_of($ways, fn($x) => $x['cents'], fn($x) => $many($x['n'], 'payment', 'payments') . ', ' . money($x['cents']), 7) ?><?php else: ?><p class="muted">No payments in this time.</p><?php endif; ?></section>
</div>
<?php endif; ?>
<section class="card">
  <h2>For your records</h2>
  <p>Lists for Excel, Google Sheets or your accountant, for the time chosen above.</p>
  <div class="btn-row"><a class="btn" href="export.php?what=orders&amp;period=<?= $period ?>">Download the orders</a><a class="btn btn-line" href="export.php?what=payments&amp;period=<?= $period ?>">Download the payments</a></div>
  <details><summary>The twelve months as a table</summary>
    <div class="table-wrap"><table><thead><tr><th>Month</th><th class="num">Received</th><th class="num">Orders</th></tr></thead><tbody>
      <?php foreach (array_reverse($months, true) as $k => $m): ?><tr><td><?= h(DateTimeImmutable::createFromFormat('!Y-m', $k)->format('F Y')) ?></td><td class="num"><?= h(money($m['money'], true)) ?></td><td class="num"><?= $m['orders'] ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
  </details>
</section>
<?php admin_foot();
