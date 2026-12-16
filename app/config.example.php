<?php
/* Settings for the booking system.

   Copy this file to app/config.php on the server and fill it in. config.php is never
   committed to git. Each value can also come from an environment variable of the same
   name (set in the hosting panel), which wins over this file.

   Keys, passwords and the database password go here or in the environment, never in
   any other file. */
return [
    // The site's public address, without a slash at the end.
    'APP_URL' => 'https://completedroneimagery.com',

    // Database. MySQL on the hosting account:
    //   'DB_DSN' => 'mysql:host=localhost;dbname=cdi;charset=utf8mb4',
    // or a single file (SQLite), handy for testing:
    //   'DB_DSN' => 'sqlite:' . __DIR__ . '/../storage/cdi.sqlite',
    'DB_DSN' => 'mysql:host=localhost;dbname=cdi;charset=utf8mb4',
    'DB_USER' => '',
    'DB_PASS' => '',

    // Stripe (the company's existing account). Use the test keys (sk_test_...) until the
    // client approves live payments. Leave empty to turn online payment off; customers
    // can still book and choose an invoice.
    'STRIPE_SECRET_KEY' => '',
    // From Stripe, Developers, Webhooks, the endpoint for /api/stripe-webhook.php.
    'STRIPE_WEBHOOK_SECRET' => '',

    // Email. 'smtp' sends through a mail server (Google Workspace or the hosting
    // account's), 'mail' uses the server's built in mail(), 'log' only saves the emails
    // in storage/mail (for testing).
    'MAIL_TRANSPORT' => 'smtp',
    'SMTP_HOST' => 'smtp.gmail.com',
    'SMTP_PORT' => 587,
    'SMTP_SECURE' => 'tls',          // 'tls' (port 587) or 'ssl' (port 465)
    'SMTP_USER' => 'media@completedroneimagery.com',
    'SMTP_PASS' => '',               // for Google Workspace: an app password
    'MAIL_FROM' => 'media@completedroneimagery.com',
    'MAIL_FROM_NAME' => 'Complete Drone Imagery',

    // Needed once, to create the first admin login at /admin/setup.php. Pick a long
    // random phrase (12 characters or more), use it on the setup page, then delete it.
    'ADMIN_SETUP_KEY' => '',
];
