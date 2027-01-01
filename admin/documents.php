<?php
/* Documents: every file the business uses, what each one is for, and who gets it. Only
   the ones marked for customers to read online are public (DOC_PUBLIC in app/content.php),
   and that needs its own tick. The rest stay here and in emails. */
require __DIR__ . '/../app/admin.php';
require_once __DIR__ . '/../app/content.php';
$me = require_admin();

const DOC_BUILT_IN = ['media-services-agreement', 'residential-pre-shoot-checklist', 'creative-process', 'web-development-agreement', 'web-development-process',
    'privacy-policy', 'residential-guide', 'commercial-guide', 'construction-guide', 'events-guide', 'sports-guide', 'business-guide', 'food-guide', 'headshots-guide'];

// open any document here, also the private ones
if (isset($_GET['open'])) {
    $file = document_file((int) $_GET['open']);
    if (!$file) { http_response_code(404); admin_head('Not found', 'documents'); echo '<p>This document has no file yet. <a class="text-link" href="documents.php">Back to documents</a></p>'; admin_foot(); exit; }
    header('Content-Type: ' . $file[1]);
    header('Content-Length: ' . strlen($file[2]));
    header('Content-Disposition: ' . ($file[1] === 'application/pdf' && empty($_GET['dl']) ? 'inline' : 'attachment') . '; filename="' . $file[0] . '"');
    header('Cache-Control: private, no-store');
    echo $file[2];
    exit;
}

$services = [];
foreach (rows('SELECT slug, name FROM services ORDER BY sort, id') as $s) $services[$s['slug']] = $s['name'];

if (is_post()) {
    $back = 'documents.php';
    try {
        if (!$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) throw new InvalidArgumentException('The file is too big. Documents can be up to ' . (int) (DOC_MAX_BYTES / 1048576) . ' MB.');
        $id = (int) ($_POST['id'] ?? 0);
        $old = $id ? row('SELECT ' . DOC_COLUMNS . ' FROM documents WHERE id = ?', [$id]) : null;
        if ($id && !$old) throw new InvalidArgumentException('That document was already deleted.');
        $action = (string) ($_POST['action'] ?? 'save');
        if ($action === 'delete' && $old) {
            if (in_array($old['slug'], DOC_BUILT_IN, true)) throw new InvalidArgumentException('This document came with the website. Switch it off instead.');
            q('DELETE FROM documents WHERE id = ?', [$id]);
            notify_admin_change('admin_catalog', 'Document deleted: ' . $old['title'], 'A document was deleted', admin_who($me), ['Deleted: ' . $old['title']], 'documents.php');
            flash('Document deleted.');
        } elseif ($action === 'remove_file' && $old) {
            update('documents', $id, ['file_name' => null, 'mime' => null, 'size_bytes' => 0, 'data' => null, 'version' => (int) $old['version'] + 1, 'updated_at' => now_utc()]);
            notify_admin_change('admin_catalog', 'Document file removed: ' . $old['title'], 'A document\'s file was removed', admin_who($me), ['Removed: ' . $old['file_name']], 'documents.php');
            flash($old['file_url'] ? 'File removed. The file that came with the website is used again.' : 'File removed. The document isn\'t used until it has a file.');
        } else {
            $back .= $old ? '?doc=' . $id . '#doc-' . $id : '?doc=new#doc-new';
            $picked = fn(string $field, array $allowed) => implode(',', array_values(array_intersect(array_keys($allowed), array_map('strval', (array) ($_POST[$field] ?? [])))));
            $purposes = $picked('purposes', DOC_PURPOSES);
            $uses = csv_list($purposes);
            $data = [
                'title' => clean_line($_POST['title'] ?? '', 120),
                'description' => clean_line($_POST['description'] ?? '', 400),
                'section' => clean_line($_POST['section'] ?? '', 80),
                'purposes' => $purposes,
                'services' => $picked('services', $services),
                'audience' => isset(DOC_AUDIENCES[$_POST['audience'] ?? '']) ? (string) $_POST['audience'] : 'all',
                'attach_to' => in_array('attachment', $uses, true) ? $picked('attach_to', EMAIL_TEMPLATES) : '',
                'sort' => (int) ($_POST['sort'] ?? 0),
                'active' => empty($_POST['active']) ? 0 : 1,
                'updated_at' => now_utc(),
            ];
            if ($data['title'] === '') throw new InvalidArgumentException('Enter the document\'s name.');
            if (!$uses) throw new InvalidArgumentException('Tick what the document is for. Choose Internal to keep it to yourself.');
            if (in_array('internal', $uses, true) && count($uses) > 1) throw new InvalidArgumentException('An internal document can\'t have another use. Untick Internal, or untick the others.');
            if (in_array('attachment', $uses, true) && $data['attach_to'] === '') throw new InvalidArgumentException('Tick the emails this document is attached to.');
            $file = uploaded_document('file');
            $mime = $file['mime'] ?? ($old ? ((int) $old['size_bytes'] > 0 ? $old['mime'] : 'application/pdf') : 'application/pdf');
            if (in_array('agreement', $uses, true) && $mime !== DOC_TYPES['pdf']) throw new InvalidArgumentException('An agreement has to be a PDF, so it can be signed.');
            // nothing becomes public by accident: a new public document, or a new file for one, needs its own yes
            $public = document_public($data + ['purposes' => $purposes]);
            if ($public && (!$old || !document_public($old) || $file) && empty($_POST['confirm_public'])) {
                throw new InvalidArgumentException('This puts the document on the public website. Tick "This document is meant for customers" to confirm, or choose another use.' . ($file ? ' Choose the file again too.' : ''));
            }
            if ($file) $data += $file + ['version' => $old ? (int) $old['version'] + 1 : 1];
            if ($old) update('documents', $id, $data);
            else $id = insert('documents', $data + ['slug' => document_slug($data['title'])]);
            $words = fn(string $csv) => implode(', ', array_map(fn($p) => DOC_PURPOSES[$p][0], csv_list($csv)));
            $what = $old ? change_lines($old, $data, ['title' => 'Name', 'description' => 'Description', 'section' => 'Heading', 'audience' => 'For', 'active' => 'In use']) : ['Added: ' . $data['title']];
            if (!$old || $old['purposes'] !== $purposes) $what[] = 'Used for: ' . $words($purposes);
            if ($public && (!$old || !document_public($old))) $what[] = 'It\'s now on the public website.';
            if ($file) $what[] = ($old ? 'New file: ' : 'File: ') . $file['file_name'];
            if ($what) notify_admin_change('admin_catalog', ($old ? 'Document changed: ' : 'Document added: ') . $data['title'], $old ? 'A document was changed' : 'A document was added', admin_who($me), $what, 'documents.php');
            flash('Document saved.' . ($public ? ' The website shows it within a minute or two.' : ''));
            $back = 'documents.php#doc-' . $id;
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect($back);
}

$docs = documents(true);
$sections = array_values(array_unique(array_filter(array_map(fn($d) => (string) $d['section'], $docs))));
$show = (string) ($_GET['use'] ?? '');
if (!isset(DOC_PURPOSES[$show])) $show = '';
$open = (string) ($_GET['doc'] ?? '');
$list = array_values(array_filter($docs, fn($d) => $show === '' || document_has($d, $show)));
$tabs = ['' => 'All'];
foreach (DOC_PURPOSES as $k => [$name]) $tabs[$k] = $name;
admin_head('Documents', 'documents');

function document_form(array $d, array $services): void
{
    $new = empty($d['id']);
    $n = $new ? 'new' : (int) $d['id'];
    $has = !$new && (int) $d['size_bytes'] > 0;
    $uses = csv_list($d['purposes'] ?? 'internal');
    $boxes = function (string $field, array $options, array $on) use ($n): string {
        $out = '';
        foreach ($options as $k => $label) $out .= '<label class="check"><input type="checkbox" name="' . $field . '[]" value="' . h($k) . '"' . (in_array((string) $k, $on, true) ? ' checked' : '') . '> ' . h($label) . '</label>';
        return $out;
    };
    echo '<form method="post" enctype="multipart/form-data" class="doc-form" data-doc-form>' . csrf_field();
    if (!$new) echo '<input type="hidden" name="id" value="' . $n . '">';
    echo '<div class="cols"><div>' . input('title', $d['title'] ?? '', 'Name', ['id' => 'title-' . $n, 'required' => true, 'maxlength' => '120'])
        . input('description', $d['description'] ?? '', 'Short description', ['id' => 'description-' . $n, 'type' => 'textarea', 'rows' => '2', 'maxlength' => '400']) . '</div><div>'
        . '<div class="field"><label for="file-' . $n . '">' . ($new || (!$has && empty($d['file_url'])) ? 'File' : 'Replace the file') . '</label>'
        . '<input id="file-' . $n . '" type="file" name="file" accept=".pdf,.docx" data-max="' . DOC_MAX_BYTES . '">'
        . '<p class="hint">PDF or Word (.docx), up to ' . (int) (DOC_MAX_BYTES / 1048576) . ' MB.</p></div>'
        . '<div class="switches">' . checkbox('active', $new || !empty($d['active']), 'In use') . '</div></div></div>';
    echo '<fieldset class="field notify-types"><legend>What it\'s for</legend>';
    foreach (DOC_PURPOSES as $k => [$name, $say]) {
        echo '<label class="notify-type"><input type="checkbox" name="purposes[]" value="' . $k . '" data-use="' . $k . '"' . (in_array($k, $uses, true) ? ' checked' : '') . '><span><strong>' . h($name) . (in_array($k, DOC_PUBLIC, true) ? ' <span class="badge">Public</span>' : '') . '</strong><span class="muted">' . h($say) . '</span></span></label>';
    }
    echo '</fieldset>';
    echo '<div class="doc-confirm" data-when="' . implode(' ', DOC_PUBLIC) . '">' . checkbox('confirm_public', false, 'This document is meant for customers. Anyone may read it on the website.') . '<p class="hint">Needed when it becomes public, and for each new file of a public document.</p></div>';
    echo '<div class="cols"><div data-when="resources">' . input('section', $d['section'] ?? '', 'Heading on the Resources page', ['id' => 'section-' . $n, 'list' => 'sections', 'maxlength' => '80', 'hint' => 'Documents with the same heading are listed together. A new heading makes a new group.'])
        . '</div><div data-when="resources">' . input('sort', $d['sort'] ?? 10, 'Order in its group', ['id' => 'sort-' . $n, 'type' => 'number']) . '</div></div>';
    echo '<fieldset class="field" data-when="attachment"><legend>Attach it to these emails</legend><div class="checks">' . $boxes('attach_to', array_map(fn($t) => $t[0], array_filter(EMAIL_TEMPLATES, fn($k) => !str_starts_with($k, 'web_'), ARRAY_FILTER_USE_KEY)), csv_list($d['attach_to'] ?? '')) . '</div></fieldset>';
    echo '<div data-when="requirements agreement attachment preshoot"><fieldset class="field"><legend>For these services</legend><div class="checks">' . $boxes('services', $services, csv_list($d['services'] ?? '')) . '</div><p class="hint">None ticked means every service.</p></fieldset>';
    $id = 'audience-' . $n;
    echo '<div class="field"><label for="' . $id . '">For these customers</label><select id="' . $id . '" name="audience">';
    foreach (DOC_AUDIENCES as $k => $label) echo '<option value="' . $k . '"' . ($k === ($d['audience'] ?? 'all') ? ' selected' : '') . '>' . h($label) . '</option>';
    echo '</select></div></div>';
    echo '<div class="form-actions"><button class="btn" type="submit">' . ($new ? 'Add document' : 'Save') . '</button>';
    if ($has) echo '<button class="btn btn-line" type="submit" name="action" value="remove_file" formnovalidate data-confirm="Remove the uploaded file?">Remove file</button>';
    if (!$new && !in_array($d['slug'], DOC_BUILT_IN, true)) echo '<button class="btn btn-danger" type="submit" name="action" value="delete" formnovalidate data-confirm="Delete this document and its file? This can\'t be undone.">Delete</button>';
    echo '</div></form>';
}
?>
<div class="page-head">
  <h1>Documents</h1>
  <p class="muted">Every document and what it's used for. Only documents marked Public are on the <a href="<?= h(site_url('resources.html')) ?>" target="_blank" rel="noopener">website</a>. The others stay here and in the emails you choose.</p>
</div>
<datalist id="sections"><?php foreach ($sections as $s): ?><option value="<?= h($s) ?>"><?php endforeach; ?></datalist>
<?= filter_tabs('documents.php', 'use', $show, $tabs) ?>
<section class="card" id="doc-new">
  <details<?= $open === 'new' ? ' open' : '' ?>><summary class="doc-add">Add a document</summary><?php document_form([], $services); ?></details>
</section>
<?php if (!$list): ?><section class="card"><p class="muted">No document has this use yet.</p></section><?php endif; ?>
<?php foreach ($list as $d): $path = document_path($d); $public = document_public($d);
  $for = array_map(fn($s) => $services[$s] ?? $s, csv_list($d['services'])); ?>
  <section class="card doc" id="doc-<?= (int) $d['id'] ?>">
    <div class="card-head">
      <h2><?= h($d['title']) ?></h2>
      <span><?php if (!$d['active']): ?><?= badge('cancelled', 'Off') ?><?php elseif ($path === ''): ?><?= badge('pending', 'Needs a file') ?><?php elseif ($public): ?><?= badge('confirmed', 'Public') ?><?php else: ?><?= badge('pending', 'Private') ?><?php endif; ?></span>
    </div>
    <dl class="facts">
      <div><dt>Used for</dt><dd><?= h(implode(', ', array_map(fn($p) => DOC_PURPOSES[$p][0], csv_list($d['purposes']))) ?: 'Nothing yet') ?></dd></div>
      <?php if (document_has($d, 'attachment')): ?><div><dt>Attached to</dt><dd><?= h(implode(', ', array_map(fn($t) => EMAIL_TEMPLATES[$t][0] ?? $t, csv_list($d['attach_to'])))) ?></dd></div><?php endif; ?>
      <?php if (array_intersect(['requirements', 'agreement', 'attachment', 'preshoot'], csv_list($d['purposes']))): ?><div><dt>For</dt><dd><?= h($for ? implode(', ', $for) : 'Every service') ?>. <?= h(DOC_AUDIENCES[$d['audience']] ?? '') ?>.</dd></div><?php endif; ?>
      <div><dt>File</dt><dd><?php if ($path === ''): ?>No file yet.<?php else: ?>
        <a class="text-link" href="documents.php?open=<?= (int) $d['id'] ?>" target="_blank" rel="noopener"><?= h((int) $d['size_bytes'] > 0 ? $d['file_name'] : basename((string) $d['file_url'])) ?></a><?= (int) $d['size_bytes'] > 0 ? ', ' . h(file_size_text((int) $d['size_bytes'])) . ', changed ' . h(local_stamp($d['updated_at'])) : ', came with the website' ?>
        <?php endif; ?></dd></div>
    </dl>
    <details<?= $open === (string) $d['id'] ? ' open' : '' ?>><summary>Change this document</summary><?php document_form($d, $services); ?></details>
  </section>
<?php endforeach; ?>
<?php admin_foot();
