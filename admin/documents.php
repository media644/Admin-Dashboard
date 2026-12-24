<?php
/* Documents: the files on the website's Resources page. Replace, add, hide or delete. */
require __DIR__ . '/../app/admin.php';
require_once __DIR__ . '/../app/content.php';
$me = require_admin();

const DOC_BUILT_IN = ['media-services-agreement', 'residential-pre-shoot-checklist', 'creative-process', 'privacy-policy', 'terms-of-service'];

if (is_post()) {
    try {
        $id = (int) ($_POST['id'] ?? 0);
        $old = $id ? row('SELECT ' . DOC_COLUMNS . ' FROM documents WHERE id = ?', [$id]) : null;
        if ($id && !$old) throw new InvalidArgumentException('That document was already deleted.');
        $action = (string) ($_POST['action'] ?? 'save');
        if ($action === 'delete' && $old) {
            if (in_array($old['slug'], DOC_BUILT_IN, true)) throw new InvalidArgumentException('This document is part of the website. Hide it instead.');
            q('DELETE FROM documents WHERE id = ?', [$id]);
            notify_admin_change('admin_catalog', 'Document deleted: ' . $old['title'], 'A website document was deleted', admin_who($me), ['Deleted: ' . $old['title']], 'documents.php');
            flash('Document deleted.');
        } elseif ($action === 'remove_file' && $old) {
            update('documents', $id, ['file_name' => null, 'mime' => null, 'size_bytes' => 0, 'data' => null, 'version' => (int) $old['version'] + 1, 'updated_at' => now_utc()]);
            notify_admin_change('admin_catalog', 'Document file removed: ' . $old['title'], 'A website document\'s file was removed', admin_who($me), ['Removed: ' . $old['file_name']], 'documents.php');
            flash($old['file_url'] ? 'File removed. The website shows its earlier version again.' : 'File removed. The website doesn\'t list this document until it has a file.');
        } else {
            $data = [
                'title' => clean_line($_POST['title'] ?? '', 120),
                'description' => clean_line($_POST['description'] ?? '', 400),
                'sort' => (int) ($_POST['sort'] ?? 0),
                'active' => empty($_POST['active']) ? 0 : 1,
                'updated_at' => now_utc(),
            ];
            if ($data['title'] === '') throw new InvalidArgumentException('Enter the document\'s name.');
            $file = uploaded_document('file');
            if ($file) $data += $file + ['version' => $old ? (int) $old['version'] + 1 : 1];
            if ($old) update('documents', $id, $data);
            else insert('documents', $data + ['slug' => document_slug($data['title'])]);
            $what = $old ? change_lines($old, $data, ['title' => 'Name', 'description' => 'Description', 'active' => 'Shown on the website']) : ['Added: ' . $data['title']];
            if ($file) $what[] = ($old ? 'New file: ' : 'File: ') . $file['file_name'];
            if ($what) notify_admin_change('admin_catalog', ($old ? 'Document changed: ' : 'Document added: ') . $data['title'], $old ? 'A website document was changed' : 'A website document was added', admin_who($me), $what, 'documents.php');
            flash($file ? 'Document saved with its new file. The website shows it within a minute or two.' : 'Document saved.');
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect('documents.php');
}

$docs = documents(true);
admin_head('Documents', 'documents');

function document_form(array $d): void
{
    $new = empty($d['id']);
    $has = !$new && (int) $d['size_bytes'] > 0;
    $n = (int) ($d['id'] ?? 0);
    echo '<form method="post" enctype="multipart/form-data" class="area-form">' . csrf_field();
    if (!$new) echo '<input type="hidden" name="id" value="' . (int) $d['id'] . '">';
    echo input('title', $d['title'] ?? '', 'Name', ['id' => 'title-' . $n, 'required' => true, 'maxlength' => '120']);
    echo input('description', $d['description'] ?? '', 'Short description', ['id' => 'description-' . $n, 'type' => 'textarea', 'rows' => '2', 'maxlength' => '400']);
    echo '<div class="field"><label for="file-' . $n . '">' . ($new || (!$has && empty($d['file_url'])) ? 'File' : 'Replace the file') . '</label>'
        . '<input id="file-' . $n . '" type="file" name="file" accept=".pdf,.docx" data-max="' . DOC_MAX_BYTES . '">'
        . '<p class="hint">PDF or Word (.docx), up to ' . (int) (DOC_MAX_BYTES / 1048576) . ' MB. The website lists it once it has a file.</p></div>';
    echo input('sort', $d['sort'] ?? 10, 'Order', ['id' => 'sort-' . $n, 'type' => 'number']);
    echo checkbox('active', $new || !empty($d['active']), 'Show on the website');
    echo '<div class="form-actions"><button class="btn" type="submit">' . ($new ? 'Add document' : 'Save') . '</button>';
    if ($has) echo '<button class="btn btn-line" type="submit" name="action" value="remove_file" formnovalidate data-confirm="Remove the uploaded file?">Remove file</button>';
    if (!$new && !in_array($d['slug'], DOC_BUILT_IN, true)) echo '<button class="btn btn-danger" type="submit" name="action" value="delete" formnovalidate data-confirm="Delete this document and its file? This can\'t be undone.">Delete</button>';
    echo '</div></form>';
}
?>
<div class="page-head">
  <h1>Documents</h1>
  <p class="muted">The files on the website's <a href="<?= h(site_url('resources.html')) ?>" target="_blank" rel="noopener">Resources page</a>. Choose a new file and save to replace one; the website uses it straight away, including the agreement customers accept when they book.</p>
</div>
<div class="area-grid">
<?php foreach ($docs as $d): $path = document_path($d); ?>
  <section class="card">
    <div class="card-head">
      <h2><?= h($d['title']) ?></h2>
      <?php if (!$d['active']): ?><span class="badge badge-cancelled">Hidden</span>
      <?php elseif ($path === ''): ?><span class="badge badge-pending">Needs a file</span>
      <?php else: ?><span class="badge badge-confirmed">On the website</span><?php endif; ?>
    </div>
    <p class="muted">
      <?php if ((int) $d['size_bytes'] > 0): ?>
        <a href="<?= h('../' . $path) ?>" target="_blank" rel="noopener"><?= h($d['file_name']) ?></a>, <?= h(file_size_text((int) $d['size_bytes'])) ?>, changed <?= h(local_stamp($d['updated_at'])) ?>
      <?php elseif ($path !== ''): ?>
        <a href="<?= h(site_url($path)) ?>" target="_blank" rel="noopener">The file that came with the website</a>
      <?php else: ?>
        No file yet.
      <?php endif; ?>
    </p>
    <?php document_form($d); ?>
  </section>
<?php endforeach; ?>
  <section class="card"><h2>Add a document</h2><?php document_form([]); ?></section>
</div>
<?php admin_foot();
