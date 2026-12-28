<?php
/* The website's changed text and its documents, for content.js. */
require __DIR__ . '/../app/api.php';
run_due_jobs_later();
require_once __DIR__ . '/../app/content.php';

$out = json_encode(['ok' => true, 'text' => (object) site_text(), 'documents' => documents_public()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=60');
echo $out;
