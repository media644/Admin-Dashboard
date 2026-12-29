<?php
/* Services, packages, add ons, prices, areas and payment options for the booking form.
   ?web=1: with web development. A page from before it could be ordered doesn't ask for it. */
require __DIR__ . '/../app/api.php';
run_due_jobs_later();

json_out(['ok' => true] + catalog(!empty($_GET['web'])));
