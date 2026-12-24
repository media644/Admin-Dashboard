<?php
/* Website text: the words on every page, edited in plain boxes. */
require __DIR__ . '/../app/admin.php';
require_once __DIR__ . '/../app/content.php';
$me = require_admin();

$pages = content_pages();
$name = clean((string) ($_GET['page'] ?? 'index'), 40);
$page = content_page($name) ?? ($pages[0] ?? null);

if (is_post() && $page) {
    $sent = $_POST['text'] ?? [];
    try {
        $changed = save_site_text($page, is_array($sent) ? $sent : []);
        if ($changed) {
            $lines = [];
            foreach (array_slice($changed, 0, 10) as [$old, $new]) $lines[] = mb_substr($old, 0, 140) . "\n  is now: " . mb_substr($new, 0, 140);
            if (count($changed) > 10) $lines[] = 'and ' . (count($changed) - 10) . ' more';
            notify_admin_change('admin_catalog', 'Website text changed: ' . $page['title'], 'The website\'s text was changed', admin_who($me), $lines, 'content.php?page=' . $page['page']);
        }
        flash($changed ? count($changed) . (count($changed) === 1 ? ' change' : ' changes') . ' saved. The website shows it within a minute or two.' : 'Nothing was changed.');
        redirect('content.php?page=' . $page['page']);
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
        $keep = is_array($sent) ? $sent : [];
    }
}

$have = site_text();
admin_head('Website text', 'content');
?>
<div class="page-head">
  <h1>Website text</h1>
  <p class="muted">Change the words on any page. Clear a box to bring back the original wording. To make a link, type [words](address), for example [pricing page](pricing.html).</p>
</div>
<?php if (!$page): ?>
  <p class="flash flash-error">The list of website text is missing (app/content-fields.json).</p>
<?php else: ?>
<nav class="tabs" aria-label="Website pages"><ul>
  <?php foreach ($pages as $p): ?>
    <li><a href="content.php?page=<?= h($p['page']) ?>"<?= $p['page'] === $page['page'] ? ' aria-current="page"' : '' ?>><?= h($p['title']) ?></a></li>
  <?php endforeach; ?>
</ul></nav>
<div class="content-tools">
  <div class="field"><label for="f-find">Find text on this page</label><input id="f-find" type="search" data-find placeholder="Type a word"></div>
  <a class="text-link" href="<?= h(site_url($page['page'] . '.html')) ?>" target="_blank" rel="noopener">View this page</a>
</div>
<?php if ($page['page'] === 'pricing'): ?><p class="hint">Prices and what each package includes are under <a href="services.php">Services and prices</a>.</p><?php endif; ?>
<?php if ($page['page'] === 'resources'): ?><p class="hint">The documents themselves are under <a href="documents.php">Documents</a>.</p><?php endif; ?>
<form method="post" class="content-form" action="content.php?page=<?= h($page['page']) ?>">
  <?= csrf_field() ?>
  <?php foreach ($page['groups'] as $i => $g):
      $edited = count(array_filter($g['fields'], fn($f) => isset($have[$f['key']]))); ?>
    <details class="card" data-group<?= $i === 0 || isset($keep) ? ' open' : '' ?>>
      <summary><h2><?= h($g['title']) ?></h2><?php if ($edited): ?> <span class="badge badge-confirmed"><?= $edited ?> changed</span><?php endif; ?></summary>
      <?php foreach ($g['fields'] as $f):
          $now = (string) ($keep[$f['key']] ?? $have[$f['key']] ?? $f['text']);
          $attrs = ['maxlength' => '2000', 'hint' => isset($have[$f['key']]) ? 'Original: ' . $f['text'] : ''];
          if (mb_strlen($now) > 70) $attrs += ['type' => 'textarea', 'rows' => (string) min(6, 1 + intdiv(mb_strlen($now), 80))];
          echo input('text[' . $f['key'] . ']', $now, $f['kind'], $attrs);
      endforeach; ?>
    </details>
  <?php endforeach; ?>
  <div class="form-actions sticky-save"><button class="btn" type="submit">Save changes</button></div>
</form>
<?php endif; ?>
<?php admin_foot();
