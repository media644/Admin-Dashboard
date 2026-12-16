<?php
require __DIR__ . '/../app/admin.php';

if (is_post() && csrf_ok()) {
    $_SESSION = [];
    session_regenerate_id(true);
    session_destroy();
}
redirect('login.php');
