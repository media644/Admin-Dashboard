<?php
/* Messages from the contact form. */
require __DIR__ . '/../app/admin.php';
require_admin();

if (is_post()) {
    $id = (int) ($_POST['id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'delete') { q('DELETE FROM inquiries WHERE id = ?', [$id]); flash('Message deleted.'); redirect('inquiries.php'); }
    if (in_array($action, ['new', 'replied', 'archived'], true)) { q('UPDATE inquiries SET status = ? WHERE id = ?', [$action, $id]); flash('Saved.'); }
    redirect('inquiries.php' . ($action === 'archived' ? '' : '?id=' . $id));
}

$show = (string) ($_GET['show'] ?? 'open');
$one = isset($_GET['id']) ? row('SELECT * FROM inquiries WHERE id = ?', [(int) $_GET['id']]) : null;
if ($one) q('UPDATE alerts SET read_at = ? WHERE dedupe_key = ? AND read_at IS NULL', [now_utc(), 'contact:' . (int) $one['id']]); // seen now
$list = rows('SELECT * FROM inquiries' . ($show === 'all' ? '' : " WHERE status <> 'archived'") . ' ORDER BY id DESC LIMIT 300');
admin_head('Contacts and inquiries', 'inquiries');
?>
<div class="page-head">
  <h1>Contacts and inquiries</h1>
  <p class="muted">Messages from the website's contact page.</p>
</div>
<?= filter_tabs('inquiries.php', 'show', $show === 'all' ? 'all' : '', ['' => 'Current', 'all' => 'Archived too']) ?>
<?php if ($one): ?>
  <section class="card">
    <div class="card-head"><h2><?= h($one['name']) ?> <?= badge($one['status']) ?></h2><span class="muted"><?= h(local_stamp($one['created_at'])) ?></span></div>
    <dl class="facts">
      <div><dt>Email</dt><dd><a class="text-link" href="mailto:<?= h($one['email']) ?>?subject=<?= rawurlencode('Re: your message to ' . setting('business_name')) ?>"><?= h($one['email']) ?></a></dd></div>
      <?php if ($one['phone']): ?><div><dt>Phone</dt><dd><a class="text-link" href="tel:<?= h(preg_replace('/[^0-9+]/', '', $one['phone'])) ?>"><?= h($one['phone']) ?></a></dd></div><?php endif; ?>
      <?php if ($one['service']): ?><div><dt>Service</dt><dd><?= h($one['service']) ?></dd></div><?php endif; ?>
      <div><dt>Message</dt><dd class="pre"><?= h($one['message']) ?></dd></div>
    </dl>
    <div class="form-actions">
      <?php foreach (['replied' => 'Mark as replied', 'archived' => 'Archive', 'new' => 'Mark as new'] as $act => $label): if ($one['status'] === $act) continue; ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $one['id'] ?>"><button class="btn btn-line" name="action" value="<?= $act ?>"><?= $label ?></button></form>
      <?php endforeach; ?>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $one['id'] ?>"><button class="btn btn-danger" name="action" value="delete" data-confirm="Delete this message? This can't be undone.">Delete</button></form>
    </div>
  </section>
<?php endif; ?>
<section class="card">
  <?php if (!$list): ?><p class="muted">No messages yet. Messages from the contact page show up here.</p><?php else: ?>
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
