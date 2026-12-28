<?php
/* Runs what is due: booking reminders, late invoices and transfers, unfinished payments
   and failed emails. A scheduler calls it every few minutes (.github/workflows/reminders.yml).
   It takes no input, does nothing that isn't due, runs at most once a minute and says
   nothing about bookings, so the address needs no secret. */
require __DIR__ . '/../app/api.php';

run_due_jobs();
json_out(['ok' => true]);
