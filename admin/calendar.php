<?php
/* Calendar: a month with every booking and whether it's paid, and the schedule of one day. */
require __DIR__ . '/../app/admin.php';
require_once __DIR__ . '/../app/schedule.php';
$me = require_admin();

$today = now_local()->format('Y-m-d');
$is_day = fn(string $d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && ($x = DateTimeImmutable::createFromFormat('!Y-m-d', $d)) && $x->format('Y-m-d') === $d;
$day = (string) ($_GET['day'] ?? '');
if (!$is_day($day)) $day = '';
$month = (string) ($_GET['month'] ?? '');
if (!preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $month)) $month = substr($day ?: $today, 0, 7);
if ($day !== '' && !str_starts_with($day, $month)) $day = '';

if (is_post()) {
    $action = (string) ($_POST['action'] ?? '');
    $d = (string) ($_POST['day'] ?? '');
    if ($action === 'off' && $is_day($d)) {
        if (!row('SELECT id FROM blocked_dates WHERE day = ?', [$d])) {
            insert('blocked_dates', ['day' => $d, 'reason' => clean($_POST['reason'] ?? '', 200)]);
            notify_admin_change('admin_catalog', 'Day off added: ' . short_day($d), 'A day off was added', admin_who($me), ['Closed: ' . short_day($d)], 'hours.php');
        }
        flash(short_day($d) . ' is closed for new bookings.' . (schedule_days($d, $d) ? ' What was booked already stays.' : ''));
    } elseif ($action === 'on' && $is_day($d)) {
        q('DELETE FROM blocked_dates WHERE day = ?', [$d]);
        notify_admin_change('admin_catalog', 'Day off removed: ' . short_day($d), 'A day off was removed', admin_who($me), ['Open again for bookings: ' . short_day($d)], 'hours.php');
        flash(short_day($d) . ' is open for bookings again.');
    } elseif ($action === 'feed') {
        save_setting('calendar_feed', bin2hex(random_bytes(20)));
        notify_admin_change('admin_account', 'Calendar link made', 'A private calendar link was made', admin_who($me), ['A new link shows the bookings in a phone\'s calendar. An older link stopped working.'], 'calendar.php');
        flash('Your private calendar link is ready.');
        redirect('calendar.php#phone');
    } elseif ($action === 'feed_off') {
        save_setting('calendar_feed', '');
        flash('The calendar link stopped working.');
        redirect('calendar.php#phone');
    }
    redirect('calendar.php?month=' . substr($is_day($d) ? $d : $today, 0, 7) . ($is_day($d) ? '&day=' . $d : '') . '#day');
}

$first = DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01', business_tz());
$last = $first->format('Y-m-t');
$days = schedule_days($first->format('Y-m-d'), $last);
$off = array_column(rows('SELECT day, reason FROM blocked_dates WHERE day >= ? AND day <= ?', [$first->format('Y-m-d'), $last]), 'reason', 'day');
$open = hours();
if ($day === '') $day = str_starts_with($today, $month) ? $today : ((string) array_key_first($days) ?: $first->format('Y-m-d'));
$undated = rows("SELECT * FROM bookings WHERE (day = '' OR start_time = '') AND status IN ('pending', 'confirmed') ORDER BY id DESC LIMIT 30");

$all = array_merge([], ...array_values($days));
$count = count($all);
$paid = count(array_filter($all, fn($b) => schedule_state($b)[0] === 'paid'));
$value = array_sum(array_map(fn($b) => (int) $b['total_cents'], $all));
$go = fn(string $m) => 'calendar.php?month=' . $m;
$on = $days[$day] ?? [];
$date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, business_tz());
$hours_of = $open[(int) $date->format('w')] ?? null;
$feed = calendar_feed_url();

admin_head('Calendar', 'calendar');
?>
<div class="page-head"><h1>Calendar</h1><p class="muted">Every booking on its day, in Eastern Time. Choose a day to see its schedule.</p></div>
<div class="split is-calendar">
  <section class="card">
    <div class="cal-head">
      <h2><?= h($first->format('F Y')) ?></h2>
      <nav aria-label="Months"><a class="btn btn-line" href="<?= $go($first->modify('-1 month')->format('Y-m')) ?>">Previous</a>
        <?php if (!str_starts_with($today, $month)): ?><a class="btn btn-line" href="calendar.php">Today</a><?php endif; ?>
        <a class="btn btn-line" href="<?= $go($first->modify('+1 month')->format('Y-m')) ?>">Next</a></nav>
    </div>
    <p class="muted"><?= $count ? $count . ($count === 1 ? ' booking' : ' bookings') . ' this month, ' . $paid . ' paid' . ($value ? ', worth ' . h(money($value)) : '') . '.' : 'Nothing is booked in this month yet.' ?></p>
    <div class="cal">
      <?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $w): ?><span class="cal-name" aria-hidden="true"><?= $w ?></span><?php endforeach; ?>
      <?php for ($i = 0; $i < (int) $first->format('w'); $i++): ?><span class="cal-gap"></span><?php endfor; ?>
      <?php for ($x = $first; $x->format('Y-m-d') <= $last; $x = $x->modify('+1 day')):
          $k = $x->format('Y-m-d');
          $list = $days[$k] ?? [];
          $shut = isset($off[$k]) || !$open[(int) $x->format('w')];
          $n = count($list); ?>
        <a class="cal-day<?= $k === $today ? ' is-today' : '' ?><?= $shut ? ' is-off' : '' ?><?= $k < $today ? ' is-past' : '' ?>" href="calendar.php?month=<?= $month ?>&amp;day=<?= $k ?>#day"<?= $k === $day ? ' aria-current="date"' : '' ?>
          aria-label="<?= h($x->format('l, F j') . ', ' . ($n ? $n . ($n === 1 ? ' booking' : ' bookings') : (isset($off[$k]) ? 'day off' : ($shut ? 'closed' : 'free')))) ?>">
          <span class="cal-num"><?= $x->format('j') ?></span>
          <?php foreach (array_slice($list, 0, $n > 3 ? 2 : 3) as $b): ?><span class="cal-chip mark-<?= schedule_state($b)[0] ?>"><b><?= h(str_replace(':00', '', nice_time($b['start_time']))) ?></b> <?= h($b['name']) ?></span><?php endforeach; ?>
          <?php if ($n > 3): ?><span class="cal-more"><?= $n - 2 ?> more</span><?php endif; ?>
          <?php if (isset($off[$k])): ?><span class="cal-more">Day off</span><?php endif; ?>
        </a>
      <?php endfor; ?>
    </div>
    <ul class="cal-key"><li><span class="cal-chip mark-paid"></span>Paid</li><li><span class="cal-chip mark-part"></span>Part paid, or on its way</li><li><span class="cal-chip mark-wait"></span>Not paid yet</li><li><span class="cal-chip mark-late"></span>Overdue or failed</li></ul>
  </section>
  <section class="card" id="day">
    <h2><?= h($date->format('l, F j')) ?><?= $day === $today ? ' <span class="badge badge-new">Today</span>' : '' ?></h2>
    <p class="muted"><?= isset($off[$day]) ? 'Day off' . ($off[$day] ? ': ' . h($off[$day]) : '') . '. Nobody can book it.' : ($hours_of ? 'Open ' . h(nice_time($hours_of[0])) . ' to ' . h(nice_time($hours_of[1])) . '.' : 'Closed on ' . h($date->format('l')) . 's.') ?></p>
    <?= $on ? schedule_list($on) : '<p class="day-free">Nothing booked.</p>' ?>
    <?php if ($day >= $today && ($hours_of || isset($off[$day]))): ?>
    <form method="post" class="day-off"><?= csrf_field() ?><input type="hidden" name="day" value="<?= $day ?>">
      <?php if (isset($off[$day])): ?><button class="btn btn-line" name="action" value="on">Open this day again</button>
      <?php else: ?><button class="btn btn-line" name="action" value="off">Take this day off</button><?php endif; ?>
    </form>
    <?php endif; ?>
  </section>
</div>
<?php if ($undated): ?>
<section class="card">
  <div class="card-head"><h2>No date yet</h2><span class="muted">Plan these with the customer, then add the date on the order.</span></div>
  <ul class="agenda">
    <?php foreach ($undated as $b): ?>
      <li><a href="booking.php?id=<?= (int) $b['id'] ?>"><span class="agenda-day"><strong>To plan</strong></span>
        <span class="agenda-what"><strong><?= h($b['service_name']) ?><?= $b['package_name'] ? ', ' . h($b['package_name']) : '' ?></strong><span class="muted"><?= h($b['name']) ?>, <?= h($b['phone']) ?></span></span>
        <span class="agenda-state"><span class="badge mark-<?= schedule_state($b)[0] ?>"><?= h(schedule_state($b)[1]) ?></span></span></a></li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
<section class="card" id="phone">
  <h2>On your phone</h2>
  <?php if ($feed === ''): ?>
    <p>Show the bookings in Google Calendar, Apple Calendar or Outlook. They stay up to date by themselves.</p>
    <form method="post"><?= csrf_field() ?><button class="btn" name="action" value="feed">Make a private link</button></form>
  <?php else: ?>
    <p>On an iPhone, open the link on the phone. In Google Calendar on a computer: Other calendars, From URL, then paste it. New bookings can take a few hours to show there; your email alerts come at once.</p>
    <div class="btn-row"><a class="btn" href="<?= h(preg_replace('#^https?:#', 'webcal:', $feed)) ?>">Add to this device</a><button class="btn btn-line" type="button" data-copy="<?= h($feed) ?>">Copy the link</button></div>
    <p class="muted">Whoever has this link sees your customers' names and addresses. Keep it to yourself.</p>
    <form method="post" class="btn-row"><?= csrf_field() ?><button class="linkish" name="action" value="feed" data-confirm="Make a new link? The one you use now stops working.">Make a new link</button><button class="linkish" name="action" value="feed_off" data-confirm="Stop this link? Calendars that use it stop updating.">Stop the link</button></form>
  <?php endif; ?>
</section>
<?php admin_foot();
