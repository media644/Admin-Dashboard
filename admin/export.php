<?php
/* The orders or the payments as a list (CSV) for a spreadsheet or an accountant. */
require __DIR__ . '/../app/admin.php';
require_admin();

$what = ($_GET['what'] ?? '') === 'payments' ? 'payments' : 'orders';
$from = report_from((string) ($_GET['period'] ?? 'all'));
$usd = fn($c) => $c === null ? '' : number_format((int) $c / 100, 2, '.', '');
$safe = function ($v): string { // a spreadsheet would run a cell that starts like a formula
    $v = trim(preg_replace('/\s+/u', ' ', (string) $v) ?? '');
    return preg_match('/^[=+@\t]|^-(?![\d.]+$)/', $v) ? "'" . $v : $v;
};
if ($what === 'orders') {
    $head = ['Order', 'Ordered', 'Date', 'Time', 'Service', 'Package', 'Customer', 'Company', 'Email', 'Phone', 'Address', 'Total', 'Sales tax', 'Paid', 'Payment', 'Status', 'Invoice'];
    $list = rows("SELECT b.*, i.number AS inv, i.paid_cents AS got FROM bookings b LEFT JOIN invoices i ON i.booking_id = b.id AND i.status <> 'void' WHERE b.created_at >= ? ORDER BY b.id", [$from]);
    $line = fn($b) => [$b['ref'], local_stamp($b['created_at']), $b['day'], $b['start_time'] ? nice_time($b['start_time']) : '', $b['service_name'], $b['package_name'], $b['name'], $b['company'], $b['email'], $b['phone'], booking_address($b),
        $usd($b['total_cents']), $usd($b['tax_cents']), $usd($b['got']), pay_way_label($b['payment_method']) . ', ' . strtolower(pay_state($b)), ORDER_STAGES[order_stage($b)], $b['inv']];
} else {
    $head = ['Received', 'Amount', 'How', 'Reference', 'Order', 'Invoice', 'Customer', 'Email'];
    $list = rows('SELECT p.*, b.ref, b.name, b.email, i.number AS inv FROM payments p JOIN bookings b ON b.id = p.booking_id LEFT JOIN invoices i ON i.id = p.invoice_id WHERE p.created_at >= ? ORDER BY p.id', [$from]);
    $line = fn($p) => [local_stamp($p['created_at']), $usd($p['amount_cents']), ucfirst((string) $p['method']), $p['reference'], $p['ref'], $p['inv'], $p['name'], $p['email']];
}
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $what . '-' . now_local()->format('Y-m-d') . '.csv"');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // so Excel reads the letters right
fputcsv($out, $head, ',', '"', '');
foreach ($list as $r) fputcsv($out, array_map($safe, $line($r)), ',', '"', '');
