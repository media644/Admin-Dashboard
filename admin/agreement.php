<?php
/* An order's agreement as a PDF, for signed in admins only: ?id=12 (&view=1 to open it,
   &part=1 for the document itself when the signatures are in a file of their own). */
require __DIR__ . '/../app/admin.php';
require_admin();

$file = agreement_files((int) ($_GET['id'] ?? 0))[empty($_GET['part']) ? 0 : 1] ?? null;
if (!$file) { http_response_code(404); admin_head('Not found', 'orders'); echo '<p>There is no signed copy. <a class="text-link" href="orders.php">Back to orders</a></p>'; admin_foot(); exit; }

header('Content-Type: ' . $file[1]);
header('Content-Length: ' . strlen($file[2]));
header('Content-Disposition: ' . (empty($_GET['view']) ? 'attachment' : 'inline') . '; filename="' . $file[0] . '"');
header('Cache-Control: private, no-store');
echo $file[2];
