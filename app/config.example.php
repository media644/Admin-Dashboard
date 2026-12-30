<?php
/* Settings for the booking system.

   Copy this file to app/config.php on the server and fill it in. config.php is never
   committed to git. Each value can also come from an environment variable of the same
   name (set in the hosting panel), which wins over this file.

   Keys, passwords and the database password go here or in the environment, never in
   any other file. */
return [
    // This system's own address (admin and API), without a slash at the end.
    'APP_URL' => 'https://completedroneimagery.com',
    // The public website's address, when it lives somewhere else (for example the pages
    // on Vercel and this system on its own address). Booking links in emails and Stripe
    // go here. Leave empty when both are on the same site.
    'SITE_URL' => '',
    // Other website addresses allowed to use the booking API from the browser, comma
    // separated. * matches part of a name, for preview links. SITE_URL is always allowed.
    'ALLOWED_ORIGINS' => '',
    // 1 only behind a proxy that sets X-Forwarded-For and X-Forwarded-Proto itself
    // (Vercel; the Dockerfile sets it). Never on ordinary hosting.
    'TRUST_PROXY' => '',

    // Database. On Vercel, connecting Postgres (Neon) in the project's Storage tab adds
    // DATABASE_URL, which is used when DB_DSN is empty. MySQL on the hosting account:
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
    // The publishable key (pk_test_... or pk_live_..., same mode as the secret key): shows
    // Stripe's card fields on the booking page. Without it, card payers go to Stripe Checkout.
    'STRIPE_PUBLISHABLE_KEY' => '',
    // From Stripe, Developers, Webhooks, the endpoint for /api/stripe-webhook.php. The
    // events to choose there are listed in app/webhooks.php (STRIPE_EVENTS).
    'STRIPE_WEBHOOK_SECRET' => '',

    // PayPal (optional). Stripe can't take PayPal for a business in the United States, so
    // this uses the company's own PayPal business account: developer.paypal.com, Apps and
    // credentials. Leave empty to keep PayPal off. PAYPAL_MODE is sandbox (tests) or live.
    'PAYPAL_MODE' => 'sandbox',
    'PAYPAL_CLIENT_ID' => '',
    'PAYPAL_SECRET' => '',
    // The id of the webhook for /api/paypal-webhook.php (events in app/webhooks.php).
    'PAYPAL_WEBHOOK_ID' => '',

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

    // Text messages about payments (optional), through the company's own Twilio account:
    // twilio.com, Account Info. TWILIO_FROM is its number (+19045550100) or a messaging
    // service (MG...). US numbers have to be registered in Twilio (A2P 10DLC) before the
    // phone networks deliver texts. SMS_TRANSPORT 'log' only saves the texts in
    // storage/sms (for testing). Leave everything empty to keep texts off.
    'TWILIO_ACCOUNT_SID' => '',
    'TWILIO_AUTH_TOKEN' => '',
    'TWILIO_FROM' => '',
    'SMS_TRANSPORT' => '',

    // Needed once, to create the first admin login at /admin/setup.php. Choose a long
    // random phrase (12 characters or more), use it on the setup page, then delete it.
    'ADMIN_SETUP_KEY' => '',
    // Or the SHA-256 (hex) of a one-time setup code, so the code itself is never stored.
    'ADMIN_SETUP_HASH' => '',
    // Only when a dashboard password is lost and no email can arrive: a new random phrase of
    // 20 characters or more, for admin/forgot.php?key=1. It works once. Delete it afterwards.
    'ADMIN_RESET_KEY' => '',
];
