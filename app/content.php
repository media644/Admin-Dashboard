<?php
/* Website text and documents: what the client can change without touching the code.
   Text: app/content-fields.json lists every editable piece of text on the website with
   its original wording (made by tools/content-fields.py in the website's folder); only
   changed pieces are stored, in site_text. The website puts them in place (content.js).
   Documents: the Resources page's list, stored with their files in the database, because
   files saved on Vercel's servers don't last. */
defined('CDI') || exit;

const DOC_MAX_BYTES = 4 * 1024 * 1024; // Vercel accepts requests up to 4.5 MB
const DOC_TYPES = [
    'pdf' => 'application/pdf',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
];
const DOC_COLUMNS = 'id, slug, title, description, file_url, file_name, mime, size_bytes, version, sort, active, updated_at';

/* ---- text ---- */
function content_pages(): array
{
    static $pages = null;
    if ($pages === null) {
        $raw = @file_get_contents(__DIR__ . '/content-fields.json');
        $pages = $raw ? (json_decode($raw, true) ?: []) : [];
    }
    return $pages;
}

function content_page(string $name): ?array
{
    foreach (content_pages() as $p) if ($p['page'] === $name) return $p;
    return null;
}

/* key => changed text */
function site_text(): array
{
    $out = [];
    foreach (rows('SELECT k, v FROM site_text ORDER BY k') as $r) $out[$r['k']] = (string) $r['v'];
    return $out;
}

/* One line of plain text: no markup, no line breaks. */
function clean_line(?string $s, int $max = 2000): string
{
    return clean(preg_replace('/\s+/u', ' ', (string) $s) ?? '', $max);
}

/* Links are typed as [words](address). Returns what is wrong with them, or ''. */
function link_problem(string $text): string
{
    if (!preg_match_all('/\[([^\]]+)\]\(([^)]*)\)/', $text, $m)) return '';
    foreach ($m[2] as $url) {
        if (!preg_match('~^(https?://[^\s]+|mailto:[^\s@]+@[^\s@]+|tel:[+0-9]+|#[\w-]+|[a-z0-9][\w./-]*\.html(#[\w-]+)?)$~i', $url)) {
            return 'The link address "' . $url . '" doesn\'t look right. Use a page like pricing.html, a full address starting with https://, or mailto: and an email address.';
        }
    }
    return '';
}

/* Saves the pieces of text sent for one page. Empty, or the original wording, takes the
   change away. Returns [key => [old, new]] for what changed. */
function save_site_text(array $page, array $sent): array
{
    $have = site_text();
    $changed = [];
    foreach ($page['groups'] as $g) {
        foreach ($g['fields'] as $f) {
            if (!array_key_exists($f['key'], $sent)) continue;
            $new = clean_line(is_string($sent[$f['key']]) ? $sent[$f['key']] : '');
            $old = $have[$f['key']] ?? $f['text'];
            if ($new === '') $new = $f['text'];
            if ($new === $old) continue;
            $bad = link_problem($new);
            if ($bad !== '') throw new InvalidArgumentException($bad);
            $changed[$f['key']] = [$old, $new, $new === $f['text']];
        }
    }
    foreach ($changed as $key => [$old, $new, $original]) {
        q('DELETE FROM site_text WHERE k = ?', [$key]);
        if (!$original) q('INSERT INTO site_text (k, v, updated_at) VALUES (?, ?, ?)', [$key, $new, now_utc()]);
    }
    return $changed;
}

/* ---- documents ---- */
function documents(bool $all = false): array
{
    return rows('SELECT ' . DOC_COLUMNS . ' FROM documents' . ($all ? '' : ' WHERE active = 1') . ' ORDER BY sort, id');
}

/* Where a document opens: its uploaded file, else the file that came with the website,
   else '' while there is no file yet. */
function document_path(array $d): string
{
    if ((int) $d['size_bytes'] > 0) return 'api/document.php?d=' . rawurlencode($d['slug']) . '&v=' . (int) $d['version'];
    return (string) $d['file_url'];
}

/* What the website lists: only documents that have a file. */
function documents_public(): array
{
    return array_map(fn($d) => [
        'slug' => $d['slug'], 'title' => $d['title'], 'description' => (string) $d['description'], 'url' => document_path($d),
    ], array_values(array_filter(documents(), fn($d) => document_path($d) !== '')));
}

/* The agreement customers accept when they book: the uploaded one once there is one,
   else the link in Settings. */
function agreement_link(): string
{
    $d = row('SELECT ' . DOC_COLUMNS . " FROM documents WHERE slug = 'media-services-agreement'");
    if ($d && (int) $d['size_bytes'] > 0) return app_url(document_path($d));
    return (string) setting('agreement_url');
}

function document_slug(string $title): string
{
    $base = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($title)) ?? '', '-');
    $base = substr($base !== '' ? $base : 'document', 0, 60);
    $slug = $base;
    for ($n = 2; row('SELECT id FROM documents WHERE slug = ?', [$slug]); $n++) $slug = $base . '-' . $n;
    return $slug;
}

/* Reads one uploaded file and checks it really is a PDF or Word document.
   Returns null when no file was chosen. */
function uploaded_document(string $field): ?array
{
    $f = $_FILES[$field] ?? null;
    if (!$f || is_array($f['error']) || $f['error'] === UPLOAD_ERR_NO_FILE) return null;
    $limit = 'The file is too big. Documents can be up to ' . (int) (DOC_MAX_BYTES / 1048576) . ' MB.';
    if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int) $f['size'] > DOC_MAX_BYTES) throw new InvalidArgumentException($limit);
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new InvalidArgumentException('The file didn\'t arrive. Please try again.');
    $data = (string) file_get_contents($f['tmp_name']);
    $ext = strtolower(pathinfo((string) $f['name'], PATHINFO_EXTENSION));
    $ok = ($ext === 'pdf' && str_starts_with($data, '%PDF-'))
        || ($ext === 'docx' && str_starts_with($data, "PK\x03\x04") && str_contains($data, 'word/'));
    if (!$ok) throw new InvalidArgumentException('Choose a PDF or a Word document (.docx).');
    $name = trim(preg_replace('/[^A-Za-z0-9 ._-]+/', '', pathinfo((string) $f['name'], PATHINFO_FILENAME)) ?? '');
    return ['file_name' => substr($name !== '' ? $name : 'document', 0, 120) . '.' . $ext, 'mime' => DOC_TYPES[$ext], 'size_bytes' => strlen($data), 'data' => base64_encode($data)];
}

function file_size_text(int $bytes): string
{
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
}
