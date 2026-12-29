<?php
/* Services and prices: every service, its price groups, packages and add ons. */
require __DIR__ . '/../app/admin.php';
require_admin();

$services = rows('SELECT * FROM services ORDER BY sort, id');
$cats = rows('SELECT * FROM categories ORDER BY sort, id');
$packs = rows('SELECT * FROM packages ORDER BY sort, id');
$adds = rows('SELECT * FROM addons ORDER BY sort, id');

function price_text(array $item, array $sizes): string
{
    $tiers = tiers_of($item['tiers']);
    if ($tiers !== null && $sizes) {
        $parts = [];
        foreach ($sizes as $i => $s) $parts[] = money($tiers[$i] ?? null);
        return implode(' / ', $parts);
    }
    return (!empty($item['starting_at']) && $item['price_cents'] !== null ? 'From ' : '') . money($item['price_cents'] === null ? null : (int) $item['price_cents'])
        . (isset($item['monthly_cents']) ? ', maintenance from ' . money((int) $item['monthly_cents']) . ' a month' : '');
}

admin_head('Services and prices', 'services');
?>
<div class="page-head">
  <h1>Services and prices</h1>
  <p class="muted">Changes show on the booking form and the pricing page straight away. Hidden items stay in old bookings but can't be booked.</p>
</div>
<?php foreach ($services as $s): ?>
  <section class="card">
    <div class="card-head">
      <h2><?= h($s['name']) ?> <?= $s['active'] ? '' : '<span class="badge badge-cancelled">Hidden</span>' ?></h2>
      <div class="row-actions">
        <a class="text-link" href="edit.php?type=service&amp;id=<?= (int) $s['id'] ?>">Edit service</a>
        <a class="text-link" href="edit.php?type=category&amp;service=<?= (int) $s['id'] ?>">Add a price group</a>
      </div>
    </div>
    <p class="muted"><?= h($s['description']) ?> <?= is_web($s) ? 'First meeting' : 'Default length' ?> <?= (int) $s['duration_minutes'] ?> minutes.</p>
    <?php foreach ($cats as $c): if ((int) $c['service_id'] !== (int) $s['id']) continue; $sizes = lines_of($c['sizes']); ?>
      <div class="group-box">
        <div class="card-head">
          <h3><?= h($c['title']) ?> <?= $c['active'] ? '' : '<span class="badge badge-cancelled">Hidden</span>' ?></h3>
          <div class="row-actions">
            <a class="text-link" href="edit.php?type=category&amp;id=<?= (int) $c['id'] ?>">Edit group</a>
            <a class="text-link" href="edit.php?type=package&amp;category=<?= (int) $c['id'] ?>">Add a package</a>
            <a class="text-link" href="edit.php?type=addon&amp;category=<?= (int) $c['id'] ?>">Add an add on</a>
          </div>
        </div>
        <?php if ($sizes): ?><p class="muted">Priced by size: <?= h(implode(' / ', $sizes)) ?></p><?php endif; ?>
        <div class="table-wrap"><table>
          <thead><tr><th>Package</th><th>Price</th><th>Length</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($packs as $p): if ((int) $p['category_id'] !== (int) $c['id']) continue; ?>
            <tr class="<?= $p['active'] ? '' : 'is-off' ?>">
              <td><?= h($p['title']) ?><?= $p['title'] !== $p['full_name'] ? '<br><span class="muted">' . h($p['full_name']) . '</span>' : '' ?><?= $p['active'] ? '' : ' <span class="badge badge-cancelled">Hidden</span>' ?></td>
              <td><?= h(price_text($p, $sizes)) ?></td>
              <td><?= $p['duration_minutes'] ? (int) $p['duration_minutes'] . ' min' : '<span class="muted">Default</span>' ?></td>
              <td class="num"><a class="text-link" href="edit.php?type=package&amp;id=<?= (int) $p['id'] ?>">Edit</a></td>
            </tr>
          <?php endforeach; ?>
          <?php foreach ($adds as $a): if ((int) $a['category_id'] !== (int) $c['id']) continue; ?>
            <tr class="<?= $a['active'] ? '' : 'is-off' ?>">
              <td><span class="badge badge-new">Add on</span> <?= h($a['name']) ?><?= $a['active'] ? '' : ' <span class="badge badge-cancelled">Hidden</span>' ?></td>
              <td><?= h(price_text($a, $sizes)) ?></td>
              <td></td>
              <td class="num"><a class="text-link" href="edit.php?type=addon&amp;id=<?= (int) $a['id'] ?>">Edit</a></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      </div>
    <?php endforeach; ?>
  </section>
<?php endforeach; ?>
<?php admin_foot();
