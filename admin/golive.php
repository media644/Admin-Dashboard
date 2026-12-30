<?php
/* Go live: what has to be ready before customers pay with real money, checked each time
   the page opens. Nothing here changes anything until a button is pressed. */
require __DIR__ . '/../app/admin.php';
require_once __DIR__ . '/../app/golive.php';
$me = require_admin();

if (is_post()) {
    try {
        if (($_POST['action'] ?? '') === 'hook') {
            stripe_hook_connect();
            notify_admin_change('admin_account', 'Stripe\'s updates connected', 'Stripe now sends its updates here', admin_who($me), ['Address in Stripe: ' . app_url('api/stripe-webhook.php'), 'Mode: ' . stripe_mode()], 'golive.php');
            flash('Connected. Stripe now tells this system about every payment.');
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    } catch (Throwable $e) {
        flash('Stripe didn\'t accept it: ' . $e->getMessage(), 'error');
    }
    redirect('golive.php');
}

$checks = golive_checks($me);
$left = count(array_filter($checks, fn($c) => $c[2] === 'todo'));
$words = ['done' => 'Ready', 'todo' => 'To do', 'look' => 'Optional'];
admin_head('Go live', 'settings');
?>
<div class="page-head">
  <h1>Go live</h1>
  <p class="muted"><?= $left ? $left . ($left === 1 ? ' thing' : ' things') . ' to do before customers pay with real money.' : 'Everything is ready for real payments.' ?></p>
</div>
<?php foreach (array_unique(array_column($checks, 0)) as $group): ?>
<section class="card">
  <h2><?= h($group) ?></h2>
  <ul class="golive">
    <?php foreach ($checks as [$g, $title, $state, $text, $link]): if ($g !== $group) continue; ?>
      <li class="is-<?= $state ?>">
        <span class="badge <?= $state === 'done' ? 'badge-paid' : ($state === 'todo' ? 'badge-overdue' : '') ?>"><?= $words[$state] ?></span>
        <div><strong><?= h($title) ?></strong><p><?= h($text) ?></p>
          <?php if ($link && $link[1] === 'hook'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="hook"><button class="btn" type="submit"><?= h($link[0]) ?></button></form>
          <?php elseif ($link): ?><a class="text-link" href="<?= h($link[1]) ?>"><?= h($link[0]) ?></a><?php endif; ?>
        </div>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endforeach; ?>
<p><a class="btn" href="golive.php">Check again</a></p>
<?php admin_foot();
