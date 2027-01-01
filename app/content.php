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
const DOC_COLUMNS = 'id, slug, title, description, file_url, file_name, mime, size_bytes, version, sort, active, section, purposes, services, audience, attach_to, updated_at';

/* What a document can be used for. Only 'resources' is public: everything else stays in
   the dashboard and in emails to the customers it's for. */
const DOC_PURPOSES = [
    'resources' => ['Client Resources', 'Anyone can open it on the website\'s Resources page.'],
    'requirements' => ['Booking requirements', 'Linked on the order page\'s last step, for customers to read before they order. Anyone with the link can open it.'],
    'agreement' => ['Agreement', 'Read and signed on the order page.'],
    'attachment' => ['Email attachment', 'Attached to the automatic emails you choose below.'],
    'preshoot' => ['Pre shoot instructions', 'Emailed to customers before their shoot.'],
    'internal' => ['Internal', 'Only for people with a dashboard login.'],
];
const DOC_PUBLIC = ['resources', 'requirements'];
const DOC_AUDIENCES = ['all' => 'Every customer', 'new' => 'First time customers', 'returning' => 'Returning customers', 'business' => 'Business customers (with a company name)', 'paylater' => 'Book now, pay later customers'];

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

function csv_list(?string $s): array { return array_values(array_filter(explode(',', (string) $s), fn($x) => $x !== '')); }

function document_has(array $d, string $purpose): bool { return in_array($purpose, csv_list($d['purposes']), true); }

/* May anyone open it? */
function document_public(array $d): bool
{
    return (int) $d['active'] === 1 && array_intersect(DOC_PUBLIC, csv_list($d['purposes'])) && !document_has($d, 'internal');
}

/* What the website's Resources page lists: public documents that have a file. */
function documents_public(string $purpose = 'resources'): array
{
    return array_map(fn($d) => [
        'slug' => $d['slug'], 'title' => $d['title'], 'description' => (string) $d['description'], 'section' => (string) $d['section'], 'url' => document_path($d),
        'type' => str_contains((string) $d['mime'], 'word') ? 'word' : 'pdf',
        'services' => csv_list($d['services']),
    ], array_values(array_filter(documents(), fn($d) => document_public($d) && document_has($d, $purpose) && document_path($d) !== '')));
}

/* Documents with a purpose that are for this order's service and customer, ones made for
   just this service first. The ones for every service are about shoots, so an order for a
   website only gets those that name web development. */
function documents_for(string $purpose, array $b): array
{
    static $slugs = [];
    $sid = (int) $b['service_id'];
    $slug = $slugs[$sid] ??= (string) (row('SELECT slug FROM services WHERE id = ?', [$sid])['slug'] ?? '');
    $every = !is_web($b);
    $list = array_values(array_filter(documents(), fn($d) => document_has($d, $purpose) && document_path($d) !== '' && ($every && csv_list($d['services']) === [] || in_array($slug, csv_list($d['services']), true)) && document_fits($d['audience'], $b)));
    usort($list, fn($x, $y) => ((int) ($x['services'] === '') <=> (int) ($y['services'] === '')) ?: ((int) $x['sort'] <=> (int) $y['sort']));
    return $list;
}

function document_fits(string $audience, array $b): bool
{
    if ($audience === 'business') return trim((string) $b['company']) !== '';
    if ($audience === 'paylater') return $b['payment_method'] === 'paylater';
    if ($audience === 'new' || $audience === 'returning') {
        $before = (bool) row("SELECT id FROM bookings WHERE LOWER(email) = ? AND id < ? AND status <> 'cancelled' LIMIT 1", [strtolower($b['email']), (int) $b['id']]);
        return $before === ($audience === 'returning');
    }
    return true;
}

/* Documents the owner attached to one of the automatic emails (app/templates.php). Never a
   blank agreement: an order has its own copy, and that one is attached once it's signed. */
function documents_attached(string $template, ?array $b): array
{
    $any = array_filter(documents(), fn($d) => document_has($d, 'attachment') && !document_has($d, 'agreement') && in_array($template, csv_list($d['attach_to']), true));
    if (!$any) return [];
    if (!$b) return array_values(array_filter($any, fn($d) => $d['services'] === '' && $d['audience'] === 'all' && document_path($d) !== ''));
    return array_values(array_filter(documents_for('attachment', $b), fn($d) => !document_has($d, 'agreement') && in_array($template, csv_list($d['attach_to']), true)));
}

/* The ones of them that are made for this order's service, like its Client Guide. */
function documents_for_service(string $template, array $b): array
{
    return array_values(array_filter(documents_attached($template, $b), fn($d) => csv_list($d['services']) !== [] && document_file((int) $d['id']) !== null));
}

/* A document as an email attachment: [name, type, contents], or null without a file. The
   ones that came with the website are also in app/docs. */
function document_file(int $id): ?array
{
    $d = row('SELECT * FROM documents WHERE id = ?', [$id]);
    if (!$d) return null;
    if ((int) $d['size_bytes'] > 0) {
        $data = base64_decode((string) $d['data'], true);
        return $data === false ? null : [(string) $d['file_name'], (string) $d['mime'], $data];
    }
    $file = __DIR__ . '/docs/' . basename((string) $d['file_url']);
    return $d['file_url'] && is_file($file) ? [basename($file), 'application/pdf', (string) file_get_contents($file)] : null;
}

/* The agreement customers accept when they book: the uploaded one once there is one,
   else the link in Settings. */
function agreement_link(): string
{
    $d = row('SELECT ' . DOC_COLUMNS . " FROM documents WHERE slug = 'media-services-agreement'");
    if ($d && (int) $d['size_bytes'] > 0 && document_public($d)) return app_url(document_path($d));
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
