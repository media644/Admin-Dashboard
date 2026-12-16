<?php
/* Business hours, booking rules and days off. */
require __DIR__ . '/../app/admin.php';
require_admin();

$days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
if (is_post()) {
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'hours') {
            $h = [];
            foreach ($days as $i => $d) {
                $open = (string) ($_POST['open'][$i] ?? '');
                $close = (string) ($_POST['close'][$i] ?? '');
                if (empty($_POST['on'][$i])) { $h[$i] = null; continue; }
                if (!preg_match('/^\d{2}:\d{2}$/', $open) || !preg_match('/^\d{2}:\d{2}$/', $close) || $close <= $open) {
                    throw new InvalidArgumentException('Check the hours for ' . $d . ': closing has to be after opening.');
                }
                $h[$i] = [$open, $close];
            }
            save_setting('hours', json_encode($h));
            save_setting('slot_minutes', (string) (in_array((int) $_POST['slot_minutes'], [15, 30, 60], true) ? (int) $_POST['slot_minutes'] : 30));
            save_setting('buffer_minutes', (string) max(0, min(240, (int) $_POST['buffer_minutes'])));
            save_setting('lead_hours', (string) max(0, min(720, (int) $_POST['lead_hours'])));
            save_setting('window_days', (string) max(7, min(365, (int) $_POST['window_days'])));
            flash('Hours saved.');
        } elseif ($action === 'block') {
            $day = (string) ($_POST['day'] ?? '');
            $until = (string) ($_POST['until'] ?? '') ?: $day;
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) || $until < $day) throw new InvalidArgumentException('Pick the day off (and the last day, for a longer break).');
            $d = new DateTimeImmutable($day);
            $n = 0;
            while ($d->format('Y-m-d') <= $until && $n < 120) {
                if (!row('SELECT id FROM blocked_dates WHERE day = ?', [$d->format('Y-m-d')])) {
                    insert('blocked_dates', ['day' => $d->format('Y-m-d'), 'reason' => clean($_POST['reason'] ?? '', 200)]);
                }
                $d = $d->modify('+1 day');
                $n++;
            }
            flash($n === 1 ? 'Day off added.' : $n . ' days off added.');
        } elseif ($action === 'unblock') {
            q('DELETE FROM blocked_dates WHERE id = ?', [(int) ($_POST['id'] ?? 0)]);
            flash('Day off removed.');
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect('hours.php');
}

$hours = hours();
$blocked = rows('SELECT * FROM blocked_dates WHERE day >= ? ORDER BY day', [now_local()->format('Y-m-d')]);
admin_head('Hours', 'hours');
?>
<div class="page-head">
  <h1>Hours and booking rules</h1>
  <p class="muted">Customers can only pick start times inside these hours, with the shoot finishing by closing time. Times are Eastern Time.</p>
</div>
<section class="card">
  <h2>Weekly hours</h2>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="hours">
    <div class="table-wrap"><table class="hours">
      <thead><tr><th>Day</th><th>Open</th><th>From</th><th>To</th></tr></thead>
      <tbody>
      <?php foreach ($days as $i => $d): $on = $hours[$i] !== null; ?>
        <tr>
          <td><?= h($d) ?></td>
          <td><label class="check"><input type="checkbox" name="on[<?= $i ?>]" value="1"<?= $on ? ' checked' : '' ?>> <span class="visually-hidden"><?= h($d) ?></span> Open</label></td>
          <td><label class="visually-hidden" for="o<?= $i ?>"><?= h($d) ?> from</label><input id="o<?= $i ?>" type="time" step="900" name="open[<?= $i ?>]" value="<?= h($hours[$i][0] ?? '09:00') ?>"></td>
          <td><label class="visually-hidden" for="c<?= $i ?>"><?= h($d) ?> to</label><input id="c<?= $i ?>" type="time" step="900" name="close[<?= $i ?>]" value="<?= h($hours[$i][1] ?? '17:00') ?>"></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <div class="grid-form">
      <?= select('slot_minutes', setting('slot_minutes', '30'), 'Start times every', [15 => '15 minutes', 30 => '30 minutes', 60 => '60 minutes']) ?>
      <?= input('buffer_minutes', setting('buffer_minutes', '30'), 'Travel time between shoots (minutes)', ['type' => 'number', 'min' => '0', 'max' => '240', 'step' => '15']) ?>
      <?= input('lead_hours', setting('lead_hours', '24'), 'Book at least this many hours ahead', ['type' => 'number', 'min' => '0', 'max' => '720']) ?>
      <?= input('window_days', setting('window_days', '90'), 'Book up to this many days ahead', ['type' => 'number', 'min' => '7', 'max' => '365']) ?>
    </div>
    <button class="btn" type="submit">Save hours</button>
  </form>
</section>
<section class="card">
  <h2>Days off</h2>
  <form method="post" class="inline-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="block">
    <?= input('day', '', 'Day off', ['type' => 'date', 'required' => true]) ?>
    <?= input('until', '', 'Until (optional)', ['type' => 'date']) ?>
    <?= input('reason', '', 'Reason (only you see it)', ['placeholder' => 'Holiday']) ?>
    <button class="btn" type="submit">Add</button>
  </form>
  <?php if (!$blocked): ?><p class="muted">No days off coming up.</p><?php else: ?>
  <ul class="plain-list">
    <?php foreach ($blocked as $d): ?>
      <li><span><?= h(short_date($d['day'])) ?><?= $d['reason'] ? ' <span class="muted">' . h($d['reason']) . '</span>' : '' ?></span>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="unblock"><input type="hidden" name="id" value="<?= (int) $d['id'] ?>"><button class="linkish" type="submit">Remove</button></form></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<?php admin_foot();
