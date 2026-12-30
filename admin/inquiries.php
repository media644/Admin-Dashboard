<?php
/* Contacts and inquiries: the messages from the website, and one contact for each person
   who wrote or ordered, with everything of theirs in one place. */
require __DIR__ . '/../app/admin.php';
require_admin();

if (is_post()) {
    $action = (string) ($_POST['action'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    if ($action === 'status') {
        $to = (string) ($_POST['status'] ?? '');
        if (isset(INQUIRY_STATUSES[$to])) { q('UPDATE inquiries SET status = ?, updated_at = ? WHERE id = ?', [$to, now_utc(), $id]); flash('Marked as ' . lcfirst(INQUIRY_STATUSES[$to]) . '.'); }
        redirect('inquiries.php?id=' . $id);
    }
    if ($action === 'delete') { q('DELETE FROM inquiries WHERE id = ?', [$id]); flash('Message deleted.'); redirect('inquiries.php'); }
    if ($action === 'contact') {
        $c = row('SELECT * FROM contacts WHERE id = ?', [$id]);
        $name = clean_line($_POST['name'] ?? '', 160);
        if (!$c) flash('That contact doesn\'t exist.', 'error');
        elseif ($name === '') flash('Enter a name.', 'error');
        else {
            update('contacts', $id, ['name' => $name, 'phone' => clean_line($_POST['phone'] ?? '', 40) ?: null, 'company' => clean_line($_POST['company'] ?? '', 160) ?: null,
                'notes' => clean($_POST['notes'] ?? '', 5000) ?: null, 'updated_at' => now_utc()]);
            flash('Contact saved.');
        }
        redirect('inquiries.php?contact=' . $id);
    }
    redirect('inquiries.php');
}

$tel = fn(string $phone) => 'tel:' . preg_replace('/[^0-9+]/', '', $phone);
$view = ($_GET['view'] ?? '') === 'contacts' ? 'contacts' : '';

/* ---------- one contact ---------- */
if (isset($_GET['contact'])) {
    $c = row('SELECT * FROM contacts WHERE id = ?', [(int) $_GET['contact']]);
    if (!$c) { http_response_code(404); admin_head('Not found', 'inquiries'); echo '<p>That contact doesn\'t exist. <a class="text-link" href="inquiries.php?view=contacts">Back to contacts</a></p>'; admin_foot(); exit; }
    $cid = (int) $c['id'];
    $orders = rows('SELECT * FROM bookings WHERE contact_id = ? ORDER BY id DESC LIMIT 100', [$cid]);
    $messages = rows('SELECT * FROM inquiries WHERE contact_id = ? ORDER BY id DESC LIMIT 100', [$cid]);
    $paid = (int) (row('SELECT SUM(p.amount_cents) AS s FROM payments p JOIN bookings b ON b.id = p.booking_id WHERE b.contact_id = ?', [$cid])['s'] ?? 0);
    $owed = (int) (row("SELECT SUM(i.total_cents - i.paid_cents) AS s FROM invoices i JOIN bookings b ON b.id = i.booking_id WHERE b.contact_id = ? AND i.status = 'open' AND b.status <> 'cancelled'", [$cid])['s'] ?? 0);
    $runs = rows('SELECT r.*, e.status AS mail_status, e.recipient, e.kind AS mail_kind FROM automation_runs r LEFT JOIN email_log e ON e.id = r.email_id WHERE r.contact_id = ? ORDER BY COALESCE(r.finished_at, r.created_at) DESC, r.id DESC LIMIT 40', [$cid]);
    admin_head($c['name'], 'inquiries');
    ?>
<p class="crumbs"><a class="text-link" href="inquiries.php?view=contacts">Contacts</a> <a class="text-link" href="inquiries.php">Messages</a></p>
<div class="page-head">
  <h1><?= h($c['name']) ?></h1>
  <p class="muted">Contact since <?= h(local_stamp($c['created_at'])) ?>, from <?= $c['source'] === 'order' ? 'an order' : 'a message' ?>. Last heard from <?= h(local_stamp($c['last_at'])) ?>.</p>
</div>
<ul class="money-sum">
  <li><strong><?= count($orders) ?></strong><span>Order<?= count($orders) === 1 ? '' : 's' ?></span></li>
  <li><strong><?= h(money($paid, true)) ?></strong><span>Paid so far</span></li>
  <li><strong><?= h(money($owed, true)) ?></strong><span>Still owed on invoices</span></li>
</ul>
<div class="split">
  <div>
    <section class="card">
      <h2>Orders</h2>
      <?php if (!$orders): ?><p class="muted">No orders yet.</p><?php else: ?>
      <div class="table-wrap"><table>
        <thead><tr><th>Order</th><th>Date</th><th>Service</th><th class="num">Total</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($orders as $b): ?>
          <tr><td><a href="booking.php?id=<?= (int) $b['id'] ?>"><?= h($b['ref']) ?></a></td><td><?= has_day($b) ? h(short_day($b['day'])) : '<span class="muted">To plan</span>' ?></td><td><?= h($b['service_name']) ?></td>
            <td class="num"><?= h(money($b['total_cents'] === null ? null : (int) $b['total_cents'], true)) ?></td><td><?= stage_badge($b) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </section>
    <section class="card">
      <h2>Messages</h2>
      <?php if (!$messages): ?><p class="muted">No messages.</p><?php else: ?>
      <ul class="alerts">
        <?php foreach ($messages as $m): ?>
          <li<?= $m['status'] === 'new' ? ' class="is-new"' : '' ?>><a href="inquiries.php?id=<?= (int) $m['id'] ?>"><strong><?= h($m['service'] ?: 'Message') ?>, <?= h(lcfirst(INQUIRY_STATUSES[$m['status']] ?? $m['status'])) ?></strong>
            <span><?= h(mb_strimwidth($m['message'], 0, 220, '…')) ?></span><time><?= h(local_stamp($m['created_at'])) ?></time></a></li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </section>
  </div>
  <section class="card">
    <h2>Details</h2>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="contact"><input type="hidden" name="id" value="<?= $cid ?>">
      <p><a class="text-link" href="mailto:<?= h($c['email']) ?>"><?= h($c['email']) ?></a><?php if ($c['phone']): ?><br><a class="text-link" href="<?= h($tel($c['phone'])) ?>"><?= h($c['phone']) ?></a><?php endif; ?></p>
      <?= input('name', $c['name'], 'Name', ['required' => true, 'maxlength' => '160']) ?>
      <?= input('phone', $c['phone'] ?? '', 'Phone', ['maxlength' => '40']) ?>
      <?= input('company', $c['company'] ?? '', 'Company', ['maxlength' => '160']) ?>
      <?= input('notes', $c['notes'] ?? '', 'Private notes', ['type' => 'textarea', 'rows' => '4', 'hint' => 'Only you see these.']) ?>
      <button class="btn" type="submit">Save contact</button>
    </form>
  </section>
</div>
<section class="card">
  <h2>Automations for this contact</h2>
  <?= $runs ? runs_table($runs, false) : '<p class="muted">Nothing ran for them yet.</p>' ?>
</section>
<?php admin_foot(); exit;
}

/* ---------- all contacts ---------- */
if ($view === 'contacts') {
    $search = clean($_GET['q'] ?? '', 100);
    $args = [];
    $where = '';
    if ($search !== '') {
        $where = ' WHERE LOWER(c.name) LIKE ? OR LOWER(c.email) LIKE ? OR LOWER(c.company) LIKE ? OR LOWER(c.phone) LIKE ?';
        $args = array_fill(0, 4, '%' . mb_strtolower($search) . '%');
    }
    $list = rows("SELECT c.*, (SELECT COUNT(*) FROM bookings b WHERE b.contact_id = c.id) AS orders, (SELECT COUNT(*) FROM inquiries i WHERE i.contact_id = c.id) AS messages FROM contacts c$where ORDER BY c.last_at DESC, c.id DESC LIMIT 300", $args);
    admin_head('Contacts', 'inquiries');
    ?>
<div class="page-head"><h1>Contacts and inquiries</h1><p class="muted">Everyone who wrote to you or placed an order, once each.</p></div>
<?= filter_tabs('inquiries.php', 'view', 'contacts', ['' => 'Messages', 'contacts' => 'Contacts']) ?>
<form class="search card" method="get" role="search">
  <input type="hidden" name="view" value="contacts">
  <?= input('q', $search, 'Search contacts', ['type' => 'search', 'placeholder' => 'Name, email, company or phone']) ?>
  <div class="filter-actions"><button class="btn" type="submit">Search</button><?php if ($search !== ''): ?><a class="text-link" href="inquiries.php?view=contacts">Clear</a><?php endif; ?></div>
</form>
<section class="card">
  <?php if (!$list): ?><p class="muted"><?= $search !== '' ? 'Nobody matches.' : 'No contacts yet. They\'re added when someone writes to you or orders.' ?></p><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Name</th><th>Email</th><th>Phone</th><th class="num">Orders</th><th class="num">Messages</th><th>Last heard from</th></tr></thead>
    <tbody>
    <?php foreach ($list as $c): ?>
      <tr><td><a href="inquiries.php?contact=<?= (int) $c['id'] ?>"><?= h($c['name']) ?></a><?= $c['company'] ? '<br><span class="muted">' . h($c['company']) . '</span>' : '' ?></td>
        <td><?= h($c['email']) ?></td><td><?= h((string) $c['phone']) ?></td><td class="num"><?= (int) $c['orders'] ?></td><td class="num"><?= (int) $c['messages'] ?></td><td><?= h(local_stamp($c['last_at'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php admin_foot(); exit;
}

/* ---------- messages ---------- */
$show = (string) ($_GET['show'] ?? '');
if ($show !== 'all' && !isset(INQUIRY_STATUSES[$show])) $show = '';
$one = isset($_GET['id']) ? row('SELECT * FROM inquiries WHERE id = ?', [(int) $_GET['id']]) : null;
if ($one) q('UPDATE alerts SET read_at = ? WHERE dedupe_key = ? AND read_at IS NULL', [now_utc(), 'contact:' . (int) $one['id']]); // seen now
$list = rows('SELECT * FROM inquiries' . ($show === '' ? " WHERE status IN ('new', 'contacted', 'in_progress')" : ($show === 'all' ? '' : ' WHERE status = ?')) . ' ORDER BY id DESC LIMIT 300', isset(INQUIRY_STATUSES[$show]) ? [$show] : []);
admin_head('Contacts and inquiries', 'inquiries');
?>
<div class="page-head">
  <h1>Contacts and inquiries</h1>
  <p class="muted">Messages from the website's contact page. A message is marked converted by itself when its sender orders.</p>
</div>
<?= filter_tabs('inquiries.php', 'view', '', ['' => 'Messages', 'contacts' => 'Contacts']) ?>
<?php if ($one): $at = $one['status']; ?>
  <section class="card">
    <div class="card-head"><h2><?= h($one['name']) ?> <?= badge($at) ?></h2><span class="muted"><?= h(local_stamp($one['created_at'])) ?></span></div>
    <dl class="facts">
      <div><dt>Email</dt><dd><a class="text-link" href="mailto:<?= h($one['email']) ?>?subject=<?= rawurlencode('Re: your message to ' . setting('business_name')) ?>"><?= h($one['email']) ?></a></dd></div>
      <?php if ($one['phone']): ?><div><dt>Phone</dt><dd><a class="text-link" href="<?= h($tel($one['phone'])) ?>"><?= h($one['phone']) ?></a></dd></div><?php endif; ?>
      <?php if ($one['service']): ?><div><dt>Service</dt><dd><?= h($one['service']) ?></dd></div><?php endif; ?>
      <div><dt>Message</dt><dd class="pre"><?= h($one['message']) ?></dd></div>
      <?php if ($one['contact_id']): ?><div><dt>Contact</dt><dd><a class="text-link" href="inquiries.php?contact=<?= (int) $one['contact_id'] ?>">Everything from <?= h($one['name']) ?></a></dd></div><?php endif; ?>
    </dl>
    <div class="form-actions">
      <form method="post" class="inline-form status-form"><?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= (int) $one['id'] ?>">
        <?= select('status', $at, 'Status', INQUIRY_STATUSES) ?><button class="btn" type="submit">Save status</button></form>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $one['id'] ?>"><button class="btn btn-danger" name="action" value="delete" data-confirm="Delete this message? This can't be undone.">Delete</button></form>
    </div>
  </section>
<?php endif; ?>
<?= filter_tabs('inquiries.php', 'show', $show, ['' => 'Open'] + INQUIRY_STATUSES + ['all' => 'All']) ?>
<section class="card">
  <?php if (!$list): ?><p class="muted"><?= $show === '' ? 'No open messages. New ones from the contact page show up here.' : 'Nothing here.' ?></p><?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>Received</th><th>From</th><th>Service</th><th>Message</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($list as $m): ?>
      <tr class="<?= $one && (int) $one['id'] === (int) $m['id'] ? 'is-current' : '' ?>">
        <td><a href="inquiries.php?id=<?= (int) $m['id'] ?>"><?= h(local_stamp($m['created_at'])) ?></a></td>
        <td><?= h($m['name']) ?><br><span class="muted"><?= h($m['email']) ?></span></td>
        <td><?= h($m['service']) ?></td>
        <td><?= h(mb_strimwidth($m['message'], 0, 90, '…')) ?></td>
        <td><?= badge($m['status']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php admin_foot();
