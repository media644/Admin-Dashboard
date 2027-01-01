<?php
/* Edit or add a service, price group, package or add on.
   edit.php?type=package&id=5          edit
   edit.php?type=package&category=2    add to a group */
require __DIR__ . '/../app/admin.php';
$me = require_admin();

$type = (string) ($_GET['type'] ?? '');
$tables = ['service' => 'services', 'category' => 'categories', 'package' => 'packages', 'addon' => 'addons'];
$names = ['service' => 'service', 'category' => 'price group', 'package' => 'package', 'addon' => 'add on'];
if (!isset($tables[$type])) redirect('services.php');
$table = $tables[$type];
$id = (int) ($_GET['id'] ?? 0);
$item = $id ? row("SELECT * FROM $table WHERE id = ?", [$id]) : null;
if ($id && !$item) redirect('services.php');
if (!$item && $type === 'service') redirect('services.php'); // services match the tiles on the order page

// the group (and its sizes) a package or add on belongs to
$catId = (int) ($item['category_id'] ?? ($_GET['category'] ?? 0));
$cat = in_array($type, ['package', 'addon'], true) ? row('SELECT * FROM categories WHERE id = ?', [$catId]) : null;
if (in_array($type, ['package', 'addon'], true) && !$cat) redirect('services.php');
$sizes = $cat ? lines_of($cat['sizes']) : [];
$serviceId = (int) ($item['service_id'] ?? ($_GET['service'] ?? 0));
$service = row('SELECT * FROM services WHERE id = ?', [$type === 'service' ? $id : ($cat ? (int) $cat['service_id'] : $serviceId)]);
$web = $service && is_web($service); // a website: a first meeting instead of a shoot
if ($type === 'category' && !row('SELECT id FROM services WHERE id = ?', [$serviceId])) redirect('services.php');

$extras = $type === 'package' ? rows('SELECT id, name FROM addons WHERE category_id = ? ORDER BY sort, id', [$catId]) : []; // what can be in the package already

$back = 'services.php';
$self = 'edit.php?type=' . $type . ($id ? '&id=' . $id : ($cat ? '&category=' . $cat['id'] : '&service=' . $serviceId));

if (is_post()) {
    try {
        if (($_POST['action'] ?? '') === 'delete' && $item && $type !== 'service') {
            if ($type === 'category') {
                q('DELETE FROM packages WHERE category_id = ?', [$id]);
                q('DELETE FROM addons WHERE category_id = ?', [$id]);
            }
            q("DELETE FROM $table WHERE id = ?", [$id]);
            $label = (string) ($item['name'] ?? $item['title'] ?? '');
            notify_admin_change('admin_catalog', ucfirst($names[$type]) . ' deleted: ' . $label, ($type === 'addon' ? 'An ' : 'A ') . $names[$type] . ' was deleted', admin_who($me), ['Deleted: ' . $label], 'services.php');
            flash('Deleted.');
            redirect($back);
        }
        $p = $_POST;
        $sort = (int) ($p['sort'] ?? 0);
        $active = empty($p['active']) ? 0 : 1;
        switch ($type) {
            case 'service':
                $data = ['name' => clean($p['name'] ?? '', 120), 'description' => clean($p['description'] ?? '', 500),
                         'duration_minutes' => max(15, min(1440, (int) ($p['duration_minutes'] ?? 120))), 'timed' => empty($p['timed']) ? 0 : 1, 'sort' => $sort, 'active' => $active];
                if ($data['name'] === '') throw new InvalidArgumentException('Enter a name.');
                break;
            case 'category':
                $data = ['title' => clean($p['title'] ?? '', 160), 'intro' => implode("\n", lines_of(clean($p['intro'] ?? '', 800))),
                         'note_title' => clean($p['note_title'] ?? '', 160) ?: null, 'note_text' => clean($p['note_text'] ?? '', 300) ?: null,
                         'sizes' => implode("\n", lines_of(clean($p['sizes'] ?? '', 1000))), 'cols' => (int) ($p['cols'] ?? 2) === 3 ? 3 : 2,
                         'service_id' => $serviceId, 'sort' => $sort, 'active' => $active];
                if ($data['title'] === '') throw new InvalidArgumentException('Enter a title.');
                if ($item && lines_of($item['sizes']) !== lines_of($data['sizes']) && count(lines_of($item['sizes'])) !== count(lines_of($data['sizes']))) {
                    flash('The number of sizes changed: check the prices of each package and add on in this group.', 'info');
                }
                if (!$item) {
                    $data['slug'] = substr(trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($data['title'])), '-'), 0, 50) ?: 'group';
                    while (row('SELECT id FROM categories WHERE slug = ?', [$data['slug']])) $data['slug'] .= '-' . random_int(2, 99);
                }
                break;
            case 'package':
            case 'addon':
                $price = null;
                $tiers = null;
                $price = parse_money((string) ($p['price'] ?? ''));
                if ($sizes) {
                    // a price per size wins; with none filled in, one price covers every size
                    $t = [];
                    foreach ($sizes as $i => $s) $t[] = parse_money((string) ($p['tier'][$i] ?? ''));
                    if (count(array_filter($t, fn($v) => $v !== null)) > 0) {
                        $tiers = implode(',', array_map(fn($v) => $v === null ? '' : (string) $v, $t));
                        $price = $t[0];
                    }
                }
                if ($type === 'package') {
                    $data = ['title' => clean($p['title'] ?? '', 160), 'full_name' => clean($p['full_name'] ?? '', 200), 'price_cents' => $price, 'tiers' => $tiers,
                             'bullets' => implode("\n", lines_of(clean($p['bullets'] ?? '', 3000))),
                             'duration_minutes' => ($p['duration_minutes'] ?? '') === '' ? null : max(15, min(1440, (int) $p['duration_minutes'])),
                             'category_id' => (int) $cat['id'], 'sort' => $sort, 'active' => $active];
                    if ($service && is_timed($service)) {
                        // the first and last start time and the block, for each size or for all
                        $rules = [];
                        foreach ($sizes ?: [''] as $i => $s) {
                            $r = [(string) ($p['rule_from'][$i] ?? ''), (string) ($p['rule_until'][$i] ?? ''), (string) ($p['rule_block'][$i] ?? '')];
                            if (implode('', $r) === '') { $rules[] = null; continue; }
                            $for = $s !== '' ? ' for ' . $s : '';
                            if (!preg_match('/^\d{2}:\d{2}$/', $r[0]) || !preg_match('/^\d{2}:\d{2}$/', $r[1]) || (int) $r[2] <= 0) throw new InvalidArgumentException('Fill in the first start, the last start and the calendar block' . $for . ', or leave all three empty.');
                            if ($r[1] < $r[0]) throw new InvalidArgumentException('Check the start times' . $for . ': the last start has to be after the first.');
                            $rules[] = [$r[0], $r[1], min(WHOLE_DAY, (int) $r[2])];
                        }
                        $data['book_rules'] = array_filter($rules) ? json_encode($rules) : null;
                    }
                    if ($extras) $data['included_addons'] = implode(',', array_values(array_intersect(array_map(fn($a) => (int) $a['id'], $extras), array_map('intval', (array) ($p['included'] ?? [])))));
                    if ($web) $data += ['starting_at' => empty($p['starting_at']) ? 0 : 1, 'monthly_cents' => parse_money((string) ($p['monthly'] ?? ''))];
                    if ($data['title'] === '') throw new InvalidArgumentException('Enter a title.');
                    if ($data['full_name'] === '') $data['full_name'] = $data['title'];
                } else {
                    $data = ['name' => clean($p['name'] ?? '', 160), 'note' => clean($p['note'] ?? '', 200) ?: null, 'price_cents' => $price, 'tiers' => $tiers,
                             'category_id' => (int) $cat['id'], 'sort' => $sort, 'active' => $active];
                    if ($data['name'] === '') throw new InvalidArgumentException('Enter a name.');
                }
                break;
        }
        if ($item) update($table, $id, $data);
        else $id = insert($table, $data);
        $label = (string) ($data['name'] ?? $data['title'] ?? '');
        $what = $item ? change_lines($item, $data, ['name' => 'Name', 'title' => 'Title', 'full_name' => 'Full name', 'price_cents' => 'Price', 'monthly_cents' => 'Monthly maintenance', 'starting_at' => 'Starting price', 'tiers' => 'Prices by size',
                'description' => 'Description', 'bullets' => 'What\'s included', 'note' => 'Note', 'intro' => 'Intro', 'sizes' => 'Sizes', 'note_title' => 'Note title',
                'note_text' => 'Note text', 'duration_minutes' => 'Length (minutes)', 'book_rules' => 'Start times and calendar block', 'included_addons' => 'Add ons already in the package', 'timed' => 'Customers choose a date and time', 'active' => 'Shown to customers'])
            : ['Added: ' . $label . (isset($data['price_cents']) ? ', ' . change_value('price_cents', $data['price_cents']) : '')];
        if ($what) notify_admin_change('admin_catalog', ($item ? 'Prices or services changed: ' : ucfirst($names[$type]) . ' added: ') . $label, ($type === 'addon' ? 'An ' : 'A ') . $names[$type] . ($item ? ' was changed' : ' was added'), admin_who($me), $what, 'services.php');
        flash(ucfirst($names[$type]) . ' saved.');
        redirect($back);
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
        redirect($self);
    }
}

$v = $item ?? ['sort' => 0, 'active' => 1, 'cols' => 2];
$title = ($item ? 'Edit ' : 'Add ') . $names[$type];
admin_head($title, 'services');
?>
<p class="crumbs"><a class="text-link" href="services.php">Services and prices</a><?= $cat ? ' / ' . h($cat['title']) : '' ?></p>
<div class="page-head"><h1><?= h($title) ?></h1></div>
<section class="card narrow">
  <form method="post">
    <?= csrf_field() ?>
    <?php if ($type === 'service'): ?>
      <?= input('name', $v['name'], 'Name', ['required' => true]) ?>
      <?= input('description', $v['description'], 'Short description', ['type' => 'textarea', 'rows' => '2']) ?>
      <?= input('duration_minutes', $v['duration_minutes'], $web ? 'Length of the first meeting in minutes' : 'Default shoot length in minutes', ['type' => 'number', 'min' => '15', 'step' => '15', 'hint' => $web ? '' : 'A package can set its own.']) ?>
      <?= checkbox('timed', is_timed($v), 'Customers choose a date and time when they order') ?>
      <p class="hint">Without it, the order has no calendar: you plan the dates with the customer and add them on the order.</p>
      <p class="hint">The photo and the link name (<?= h($v['slug']) ?>) are set on the order page.</p>
    <?php elseif ($type === 'category'): ?>
      <?= input('title', $v['title'] ?? '', 'Title', ['required' => true, 'hint' => 'Shown above the packages, for example Event Photography.']) ?>
      <?= input('intro', $v['intro'] ?? '', 'Intro', ['type' => 'textarea', 'rows' => '3', 'hint' => 'One paragraph per line.']) ?>
      <?= input('sizes', $v['sizes'] ?? '', 'Sizes (optional)', ['type' => 'textarea', 'rows' => '4', 'hint' => 'One per line, for example Up to 2,000 SQ FT. When set, each package and add on gets a price for every size.']) ?>
      <?= select('cols', $v['cols'] ?? 2, 'Cards per row on the pricing page', [2 => '2', 3 => '3']) ?>
      <?= input('note_title', $v['note_title'] ?? '', 'Custom quote box title (optional)', ['hint' => 'Shown under the packages with a Contact us button, for example Over 40 people. Leave the text empty for a Schedule a discovery call button.']) ?>
      <?= input('note_text', $v['note_text'] ?? '', 'Custom quote box text (optional)', ['placeholder' => 'Contact for custom pricing.']) ?>
    <?php elseif ($type === 'package'): ?>
      <?= input('title', $v['title'] ?? '', 'Card title', ['required' => true, 'hint' => 'The heading on the pricing card, for example Up to 2 hours.']) ?>
      <?= input('full_name', $v['full_name'] ?? '', 'Full name', ['hint' => 'Used on bookings and invoices, for example Event Photography, up to 2 hours. Leave empty to use the title.']) ?>
    <?php else: ?>
      <?= input('name', $v['name'] ?? '', 'Name', ['required' => true]) ?>
      <?= input('note', $v['note'] ?? '', 'Small note (optional)', ['hint' => 'For example Added to any 4K Listing Video.']) ?>
    <?php endif; ?>

    <?php if (in_array($type, ['package', 'addon'], true)): ?>
      <fieldset class="field">
        <legend>Price in USD</legend>
        <?php $t = tiers_of($v['tiers'] ?? null); ?>
        <?= input('price', $t === null && isset($v['price_cents']) && $v['price_cents'] !== null ? money_input((int) $v['price_cents']) : '', $sizes ? 'One price for every size' : 'Price', ['inputmode' => 'decimal']) ?>
        <?php if ($sizes): ?>
          <p class="hint">Or a price for each size (these win when filled in):</p>
          <div class="tier-grid">
          <?php foreach ($sizes as $i => $s): ?>
            <?= input('tier[' . $i . ']', $t !== null ? money_input($t[$i] ?? null) : '', $s, ['inputmode' => 'decimal']) ?>
          <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php if ($web && $type === 'package'): ?>
          <?= checkbox('starting_at', $item ? !empty($v['starting_at']) : true, 'It\'s a starting price: show "Starting at"') ?>
          <?= input('monthly', isset($v['monthly_cents']) ? money_input((int) $v['monthly_cents']) : '', 'Monthly maintenance, from (optional)', ['inputmode' => 'decimal', 'hint' => 'Customers can tick it on their order. It isn\'t charged at booking: it starts once the website is live.']) ?>
        <?php endif; ?>
        <p class="hint">Leave the price empty for "price to be confirmed": customers can still book, and you set the price before invoicing.</p>
      </fieldset>
    <?php endif; ?>

    <?php if ($type === 'package'): ?>
      <?= input('bullets', $v['bullets'] ?? '', 'What\'s included', ['type' => 'textarea', 'rows' => '5', 'hint' => 'One per line.']) ?>
      <?php if ($extras): $in = included_addons($v); ?>
      <fieldset class="field">
        <legend>Add ons already in this package</legend>
        <p class="hint">Ticked ones aren't offered with this package and are never charged on top of it. Other packages still offer them.</p>
        <?php foreach ($extras as $a): ?>
          <label class="check"><input type="checkbox" name="included[]" value="<?= (int) $a['id'] ?>"<?= in_array((int) $a['id'], $in, true) ? ' checked' : '' ?>> <span><?= h($a['name']) ?></span></label>
        <?php endforeach; ?>
      </fieldset>
      <?php endif; ?>
      <?= input('duration_minutes', $v['duration_minutes'] ?? '', $web ? 'Length of the first meeting in minutes (optional)' : 'Shoot length in minutes (optional)', ['type' => 'number', 'min' => '15', 'step' => '15', 'hint' => 'Leave empty to use the service\'s default length.']) ?>
      <?php if ($service && is_timed($service)): $rules = json_decode((string) ($v['book_rules'] ?? ''), true) ?: []; ?>
      <fieldset class="field">
        <legend>Start times and calendar block</legend>
        <p class="hint">Customers choose a start time from the first to the last one. The block counts from the start and includes setup and drive time: nothing else can be booked in it.</p>
        <?php foreach ($sizes ?: [''] as $i => $s): $r = (count($rules) === 1 ? $rules[0] : ($rules[$i] ?? null)) ?: ['', '', null]; ?>
          <?php if ($s !== ''): ?><p class="rule-size"><?= h($s) ?></p><?php endif; ?>
          <div class="rule-grid">
            <?= input('rule_from[' . $i . ']', $r[0], 'First start', ['type' => 'time', 'step' => '900']) ?>
            <?= input('rule_until[' . $i . ']', $r[1], 'Last start', ['type' => 'time', 'step' => '900']) ?>
            <?= select('rule_block[' . $i . ']', $r[2] ?? '', 'Calendar block', block_choices('Not set', $r[2] === null ? null : (int) $r[2])) ?>
          </div>
        <?php endforeach; ?>
        <p class="hint">Left empty, the general rules under <a class="text-link" href="hours.php">Hours</a> count: <?= h(block_words((int) setting('block_minutes', '360'))) ?> kept free, and the shoot ends by closing time.</p>
      </fieldset>
      <?php endif; ?>
    <?php endif; ?>

    <?= input('sort', $v['sort'] ?? 0, 'Order', ['type' => 'number', 'hint' => 'Lower numbers come first.']) ?>
    <?= checkbox('active', !empty($v['active']), 'Show on the website and allow booking') ?>
    <div class="form-actions">
      <button class="btn" type="submit">Save</button>
      <a class="text-link" href="services.php">Cancel</a>
    </div>
  </form>
  <?php if ($item && $type !== 'service'): ?>
    <form method="post" class="danger">
      <?= csrf_field() ?><input type="hidden" name="action" value="delete">
      <button class="btn btn-danger" type="submit" data-confirm="Delete this <?= h($names[$type]) ?><?= $type === 'category' ? ' and all its packages and add ons' : '' ?>? Existing bookings keep their details. This can't be undone.">Delete <?= h($names[$type]) ?></button>
      <p class="hint">To take it off the website for now, untick "Show on the website" instead.</p>
    </form>
  <?php endif; ?>
</section>
<?php admin_foot();
