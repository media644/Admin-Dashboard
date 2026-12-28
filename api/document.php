<?php
/* One public document (Client Resources or booking requirements): opens it, or downloads it
   with dl=1. Private ones answer as if they didn't exist; the dashboard opens those itself. */
require __DIR__ . '/../app/api.php';
require_once __DIR__ . '/../app/content.php';

$d = row('SELECT * FROM documents WHERE slug = ? AND active = 1', [clean((string) ($_GET['d'] ?? ''), 80)]);
if (!$d || !document_public($d)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('This document isn\'t available any more. See the Resources page on our website for the current ones.');
}
if ((int) $d['size_bytes'] === 0) {
    header('Location: ' . site_url($d['file_url'] ?: 'resources.html'), true, 302);
    exit;
}
$file = base64_decode((string) $d['data'], true);
if ($file === false) throw new RuntimeException('Document ' . $d['slug'] . ' could not be read.');
$inline = $d['mime'] === 'application/pdf' && empty($_GET['dl']);
header('Content-Type: ' . $d['mime']);
header('Content-Length: ' . strlen($file));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $d['file_name'] . '"');
header('Cache-Control: public, max-age=300');
echo $file;
