<?php
/* Service areas and travel fees. */
require __DIR__ . '/../app/admin.php';
$me = require_admin();

if (is_post()) {
    try {
        $id = (int) ($_POST['id'] ?? 0);
        if (($_POST['action'] ?? '') === 'delete' && $id) {
            $gone = row('SELECT * FROM areas WHERE id = ?', [$id]);
            q('DELETE FROM areas WHERE id = ?', [$id]);
            if ($gone) notify_admin_change('admin_catalog', 'Travel area deleted: ' . $gone['name'], 'A travel area was deleted', admin_who($me), ['Deleted: ' . $gone['name'] . ', travel fee ' . change_value('fee_cents', $gone['fee_cents'])], 'areas.php');
            flash('Area deleted.');
        } else {
            $zips = preg_split('/[^0-9]+/', (string) ($_POST['zips'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
            $zips = array_values(array_unique(array_filter($zips, fn($z) => strlen($z) === 5)));
            $data = [
                'name' => clean($_POST['name'] ?? '', 120),
                'zips' => implode(' ', $zips),
                'fee_cents' => parse_money((string) ($_POST['fee'] ?? '')),
                'sort' => (int) ($_POST['sort'] ?? 0),
                'active' => empty($_POST['active']) ? 0 : 1,
            ];
            if ($data['name'] === '') throw new InvalidArgumentException('Enter the area\'s name.');
            $old = $id ? row('SELECT * FROM areas WHERE id = ?', [$id]) : null;
            if ($id) update('areas', $id, $data); else insert('areas', $data);
            $what = $old ? change_lines($old, $data, ['name' => 'Name', 'fee_cents' => 'Travel fee', 'zips' => 'ZIP codes', 'active' => 'In use'])
                : ['Added: ' . $data['name'] . ', travel fee ' . change_value('fee_cents', $data['fee_cents'])];
            if ($what) notify_admin_change('admin_catalog', ($old ? 'Travel area changed: ' : 'Travel area added: ') . $data['name'], $old ? 'A travel area was changed' : 'A travel area was added', admin_who($me), $what, 'areas.php');
            flash('Area saved.');
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect('areas.php');
}

$areas = rows('SELECT * FROM areas ORDER BY sort, id');
admin_head('Areas and travel', 'areas');

function area_form(array $a): void
{
    $new = empty($a['id']);
    echo '<form method="post" class="area-form">' . csrf_field();
    if (!$new) echo '<input type="hidden" name="id" value="' . (int) $a['id'] . '">';
    echo input('name', $a['name'] ?? '', 'Area name', ['required' => true]);
    echo input('fee', money_input(isset($a['fee_cents']) && $a['fee_cents'] !== null ? (int) $a['fee_cents'] : null), 'Travel fee in USD', ['inputmode' => 'decimal', 'placeholder' => '0', 'hint' => 'Added to the price by itself for the ZIP codes below. Empty or 0 means nothing is added.']);
    echo input('zips', $a['zips'] ?? '', 'ZIP codes', ['type' => 'textarea', 'rows' => '2', 'hint' => 'An order with one of these ZIP codes gets the travel fee above.']);
    echo input('sort', $a['sort'] ?? 0, 'Order', ['type' => 'number']);
    echo checkbox('active', $new || !empty($a['active']), 'Use this area');
    echo '<div class="form-actions"><button class="btn" type="submit">' . ($new ? 'Add area' : 'Save') . '</button>';
    if (!$new) echo '<button class="btn btn-danger" type="submit" name="action" value="delete" data-confirm="Delete this area? Existing bookings keep their travel fee.">Delete</button>';
    echo '</div></form>';
}
?>
<div class="page-head">
  <h1>Areas and travel fees</h1>
  <p class="muted">Customers aren't asked for their area. List an area's ZIP codes here and its travel fee is added to the price by itself. For any other address no fee is added: agree on it with the customer and add it on their order.</p>
</div>
<div class="area-grid">
<?php foreach ($areas as $a): ?>
  <section class="card"><h2><?= h($a['name']) ?></h2><?php area_form($a); ?></section>
<?php endforeach; ?>
  <section class="card"><h2>Add an area</h2><?php area_form([]); ?></section>
</div>
<?php admin_foot();
