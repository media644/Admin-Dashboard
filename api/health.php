<?php
/* A quick check that the system and its database are up. Shows no private data. */
require __DIR__ . '/../app/api.php';

header('Cache-Control: no-store');
json_out([
    'ok' => true,
    'database' => db()->getAttribute(PDO::ATTR_DRIVER_NAME),
    'setup_done' => (bool) row('SELECT id FROM admins LIMIT 1'),
]);
