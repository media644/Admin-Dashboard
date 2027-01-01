<?php
/* Database tables. They are created on the first request, from this file, on MySQL,
   Postgres or SQLite, and filled with the current services and prices (app/seed.php). Money is
   stored in cents. Booking dates and times are in business time (Eastern); the
   created and updated stamps are UTC. */
defined('CDI') || exit;

const SCHEMA_VERSION = 17; // 2: sessions table, 3: invoices and payments, 4: email log, 5: December 2026 price sheet, 6: website text and documents,
                          // 7: US payment methods, deposits, sales tax, Net 30, dashboard alerts, aerials as an add on,
                          // 8: contacts, automations with their log, email templates, agreement signing, document purposes, residential pay later,
                          // 9: the way a customer wants to pay when the price isn't final yet, a separate billing email and address,
                          // 10: agreements signed on the website, with both signatures,
                          // 11: web development ordered like every other service: its packages, first meeting, agreement and first payment,
                          // 12: no aerial add on for events, construction and business, new lines in the construction packages, no bank transfers,
                          //     drone coverage in the packages, the 2 hour event video, services ordered without a date,
                          //     each package with its own start times and calendar block,
                          // 13 to 15: two step login, forgotten passwords, test orders removed,
                          // 16: add ons a package already has, the Privacy Policy and the Client Guides,
                          // 17: document titles written like titles

/* Payment choices when the booking system starts, and for a database that is upgraded
   to version 7. All of them are changed on the admin's Settings page. Orders are paid in
   full (the client's decision, December 28, 2026); deposits and Net 30 can be switched on. */
const PAY_DEFAULTS = [
    'allow_wallets' => '1',      // Apple Pay and Google Pay (with the card fields)
    'allow_scan' => '1',         // a QR code on the page, paid on a phone
    'allow_ach' => '1',          // bank account, ACH Direct Debit through Stripe
    'allow_transfer' => '0',     // bank or wire transfer: off, the client wants one way to pay by bank (December 29, 2026)
    'allow_paypal' => '1',       // needs PayPal's keys
    'card_verify' => '1',        // the customer's bank confirms a card payment (3D Secure)
    'deposit_percent' => '0',    // 0 turns deposits off
    'transfer_days' => '5',      // how long a transfer is waited for
    'stripe_tax' => '1',         // Stripe Tax works out sales tax from the address
];

/* What the CRM starts with (version 8). Changed on the Settings and Automations pages. */
const CRM_DEFAULTS = [
    'allow_paylater' => '1',            // Book now, pay later: residential real estate only
    'paylater_days' => '30',
    'coupon_code' => 'CDI10',           // the thank you coupon for a customer's next order; empty: none
    'coupon_percent' => '10',
    'allow_contact' => '1',             // Pay Later – We Will Contact You: construction progress and web development only
    'signer_name' => '',                // who signs for the business; the owner fills these in
    'signer_title' => '',
    'remind_before' => '7, 2',          // days before an invoice is due
    'remind_after' => '3, 7, 14',       // days after it was due
    'preshoot_days' => '0',             // 0: when the booking is confirmed; else days before the shoot
];

/* What web development orders start with (version 11). Changed on the Settings page. */
const WEB_DEFAULTS = [
    'web_deposit_percent' => '50',      // the first payment; 0 turns it off and websites are paid in full at booking
    'web_meeting_link' => '',           // where video meetings happen; empty: the owner emails a link for each one
    'web_tax_code' => '',               // the Stripe tax code for websites
];

function migrate(PDO $pdo): void
{
    // nearly always the tables are there and up to date: one question instead of two
    try {
        if ((int) $pdo->query("SELECT v FROM settings WHERE k = 'schema_version'")->fetchColumn() >= SCHEMA_VERSION) return;
    } catch (PDOException $e) { /* no tables yet */ }
    $driver = db_driver($pdo);
    $exists = match ($driver) {
        'sqlite' => (bool) $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'settings'")->fetch(),
        'pgsql' => (bool) $pdo->query("SELECT to_regclass('settings') IS NOT NULL")->fetchColumn(),
        default => (bool) $pdo->query("SHOW TABLES LIKE 'settings'")->fetch(),
    };
    $end = $driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $sessions = 'CREATE TABLE IF NOT EXISTS sessions (id VARCHAR(128) NOT NULL PRIMARY KEY, data TEXT, at INT NOT NULL)' . $end;
    $pk = match ($driver) {
        'mysql' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
        'pgsql' => 'SERIAL PRIMARY KEY',
        default => 'INTEGER PRIMARY KEY AUTOINCREMENT',
    };
    $money = [
        "invoices (
            id $pk,
            number VARCHAR(30) NOT NULL UNIQUE,
            year INT NOT NULL,
            seq INT NOT NULL,
            booking_id INT NOT NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'open',
            issued_on VARCHAR(10) NOT NULL,
            due_on VARCHAR(10) NOT NULL,
            bill_name VARCHAR(160) NOT NULL,
            bill_company VARCHAR(160),
            bill_email VARCHAR(190) NOT NULL,
            bill_phone VARCHAR(40),
            bill_address VARCHAR(400),
            items TEXT NOT NULL,
            total_cents INT NOT NULL,
            paid_cents INT NOT NULL DEFAULT 0,
            paid_at VARCHAR(19),
            sent_at VARCHAR(19),
            reminded_at VARCHAR(19),
            created_at VARCHAR(19) NOT NULL,
            updated_at VARCHAR(19) NOT NULL
        )",
        "payments (
            id $pk,
            booking_id INT NOT NULL,
            invoice_id INT NULL,
            amount_cents INT NOT NULL,
            method VARCHAR(60) NOT NULL,
            reference VARCHAR(160),
            note VARCHAR(300),
            created_by VARCHAR(160),
            created_at VARCHAR(19) NOT NULL
        )",
    ];
    // new passwords asked for with "Forgot password?" (app/reset.php): only fingerprints of the codes
    $resets = "admin_resets (
            id $pk,
            admin_id INT NULL,
            browser VARCHAR(64) NOT NULL,
            stage VARCHAR(10) NOT NULL,
            code VARCHAR(64),
            tries INT NOT NULL DEFAULT 0,
            sends INT NOT NULL DEFAULT 0,
            by_key INT NOT NULL DEFAULT 0,
            until_at INT NOT NULL,
            ip VARCHAR(45),
            created_at VARCHAR(19) NOT NULL
        )";
    /* Every email the system sends (alerts to the business and emails to customers), so
       the admin can see what was delivered, what failed, and send a failed one again.
       dedupe_key stops one event from being emailed twice. */
    $email_log = "email_log (
            id $pk,
            kind VARCHAR(12) NOT NULL,
            type VARCHAR(40) NOT NULL,
            dedupe_key VARCHAR(190) NULL UNIQUE,
            booking_id INT NULL,
            recipient VARCHAR(500) NOT NULL,
            subject VARCHAR(300) NOT NULL,
            body_text TEXT NOT NULL,
            body_html TEXT,
            reply_to VARCHAR(190),
            files VARCHAR(300),
            status VARCHAR(10) NOT NULL,
            attempts INT NOT NULL DEFAULT 0,
            error VARCHAR(500),
            created_at VARCHAR(19) NOT NULL,
            sent_at VARCHAR(19),
            updated_at VARCHAR(19) NOT NULL
        )";
    /* Website text changed in the admin, and the Resources page's documents. The files are
       kept here (base64), because files saved on Vercel's servers don't last. */
    $long = $driver === 'mysql' ? 'LONGTEXT' : 'TEXT';
    $content = [
        'site_text (
            k VARCHAR(80) NOT NULL PRIMARY KEY,
            v TEXT NOT NULL,
            updated_at VARCHAR(19) NOT NULL
        )',
        "documents (
            id $pk,
            slug VARCHAR(80) NOT NULL UNIQUE,
            title VARCHAR(160) NOT NULL,
            description VARCHAR(500),
            file_url VARCHAR(255),
            file_name VARCHAR(160),
            mime VARCHAR(120),
            size_bytes INT NOT NULL DEFAULT 0,
            data $long,
            version INT NOT NULL DEFAULT 0,
            sort INT NOT NULL DEFAULT 0,
            active INT NOT NULL DEFAULT 1,
            updated_at VARCHAR(19) NOT NULL
        )",
    ];
    /* What each booking pays with, and how much now (deposit) and later. Added to the
       bookings and invoices tables on new and existing databases alike. */
    $pay_columns = [
        'bookings' => [
            "pay_plan VARCHAR(10) NOT NULL DEFAULT 'full'",      // full or deposit
            'deposit_cents INT NULL',
            'tax_cents INT NULL',                                // null: no tax worked out
            'tax_calc_id VARCHAR(120) NULL',                     // Stripe Tax calculation, and its record once paid
            'tax_txn_id VARCHAR(120) NULL',
            'po_number VARCHAR(80) NULL',
            'company_ein VARCHAR(20) NULL',
            "terms VARCHAR(12) NOT NULL DEFAULT 'standard'",     // standard or net30
            'terms_status VARCHAR(12) NULL',                     // requested, approved or declined
            'request_id VARCHAR(64) NULL',                       // from the browser: the same order sent twice is saved once
            'paypal_order_id VARCHAR(64) NULL',
            'stripe_customer_id VARCHAR(120) NULL',
            'transfer_info TEXT NULL',                           // where a bank transfer goes (JSON)
            'pay_by VARCHAR(10) NULL',                           // the day a transfer is waited for
        ],
        'invoices' => [
            'po_number VARCHAR(80) NULL',
            'bill_ein VARCHAR(20) NULL',
            "terms VARCHAR(12) NOT NULL DEFAULT 'standard'",
            'tax_cents INT NULL',
        ],
    ];
    /* What happened, for the dashboard's Notifications page. Every alert is kept here, also
       when its email is switched off or couldn't be sent. */
    $alerts = "alerts (
            id $pk,
            type VARCHAR(40) NOT NULL,
            dedupe_key VARCHAR(190) NOT NULL UNIQUE,
            title VARCHAR(300) NOT NULL,
            body TEXT,
            link VARCHAR(300),
            booking_id INT NULL,
            created_at VARCHAR(19) NOT NULL,
            read_at VARCHAR(19)
        )";
    $pay_upgrade = function () use ($pdo, $pay_columns, $alerts, $end): void {
        foreach ($pay_columns as $table => $cols) foreach ($cols as $col) $pdo->exec("ALTER TABLE $table ADD COLUMN $col");
        $pdo->exec('CREATE INDEX bookings_request ON bookings (request_id)');
        $pdo->exec('CREATE TABLE ' . $alerts . $end);
        $pdo->exec('CREATE INDEX alerts_read ON alerts (read_at, id)');
    };
    /* Version 8. contacts: one row per person (email address), whatever they sent or
       ordered. automation_runs: the queue of what has to happen and the log of what did;
       one event runs one automation once (automation + event_key). agreements: each time an
       agreement was sent for signature, with the signed PDF. */
    $crm = [
        "contacts (
            id $pk,
            email VARCHAR(190) NOT NULL UNIQUE,
            name VARCHAR(160) NOT NULL,
            phone VARCHAR(40),
            company VARCHAR(160),
            source VARCHAR(20) NOT NULL DEFAULT 'inquiry',
            notes TEXT,
            created_at VARCHAR(19) NOT NULL,
            last_at VARCHAR(19) NOT NULL,
            updated_at VARCHAR(19) NOT NULL
        )",
        "automation_runs (
            id $pk,
            automation VARCHAR(40) NOT NULL,
            event_key VARCHAR(150) NOT NULL,
            trigger_text VARCHAR(200),
            contact_id INT NULL,
            booking_id INT NULL,
            invoice_id INT NULL,
            inquiry_id INT NULL,
            status VARCHAR(12) NOT NULL,
            due_at VARCHAR(19) NOT NULL,
            attempts INT NOT NULL DEFAULT 0,
            detail VARCHAR(500),
            error VARCHAR(500),
            email_id INT NULL,
            created_at VARCHAR(19) NOT NULL,
            finished_at VARCHAR(19),
            updated_at VARCHAR(19) NOT NULL
        )",
        "email_templates (
            k VARCHAR(40) NOT NULL PRIMARY KEY,
            subject VARCHAR(200) NOT NULL,
            title VARCHAR(200) NOT NULL,
            body TEXT NOT NULL,
            updated_at VARCHAR(19) NOT NULL
        )",
        "agreements (
            id $pk,
            booking_id INT NOT NULL,
            status VARCHAR(20) NOT NULL,
            provider VARCHAR(20) NOT NULL DEFAULT 'signwell',
            provider_id VARCHAR(80) NULL UNIQUE,
            test INT NOT NULL DEFAULT 0,
            file_name VARCHAR(160),
            file_hash VARCHAR(64),
            client_name VARCHAR(160),
            client_email VARCHAR(190),
            signer_name VARCHAR(160),
            signer_email VARCHAR(190),
            sign_url VARCHAR(600),
            slot VARCHAR(20),
            sent_at VARCHAR(19),
            viewed_at VARCHAR(19),
            client_signed_at VARCHAR(19),
            signed_at VARCHAR(19),
            expires_on VARCHAR(10),
            error VARCHAR(500),
            signed_size INT NOT NULL DEFAULT 0,
            signed_hash VARCHAR(64),
            signed_pdf $long,
            checked_at VARCHAR(19),
            created_at VARCHAR(19) NOT NULL,
            updated_at VARCHAR(19) NOT NULL
        )",
    ];
    $crm_columns = [
        'inquiries' => ['contact_id INT NULL', 'updated_at VARCHAR(19) NULL'],
        'bookings' => [
            'contact_id INT NULL',
            "stage VARCHAR(20) NOT NULL DEFAULT 'new'", // the order status, kept current by order_stage()
            'delivery_url VARCHAR(500) NULL',
            'delivered_at VARCHAR(19) NULL',
        ],
        'invoices' => ['viewed_at VARCHAR(19) NULL'],
        'documents' => [
            'section VARCHAR(80) NULL',                       // heading on the Client Resources page
            "purposes VARCHAR(160) NOT NULL DEFAULT ''",      // DOC_PURPOSES, comma separated
            "services VARCHAR(300) NOT NULL DEFAULT ''",      // service slugs; empty: every service
            "audience VARCHAR(20) NOT NULL DEFAULT 'all'",    // DOC_AUDIENCES
            "attach_to VARCHAR(400) NOT NULL DEFAULT ''",     // emails it is attached to
        ],
    ];
    $crm_upgrade = function () use ($pdo, $crm, $crm_columns, $end): void {
        foreach ($crm as $t) $pdo->exec('CREATE TABLE ' . $t . $end);
        foreach ($crm_columns as $table => $cols) foreach ($cols as $col) $pdo->exec("ALTER TABLE $table ADD COLUMN $col");
        foreach ([
            'CREATE UNIQUE INDEX runs_once ON automation_runs (automation, event_key)',
            'CREATE INDEX runs_due ON automation_runs (status, due_at)',
            'CREATE INDEX runs_booking ON automation_runs (booking_id)',
            'CREATE INDEX runs_email ON automation_runs (email_id)',
            'CREATE INDEX agreements_booking ON agreements (booking_id)',
            'CREATE INDEX bookings_contact ON bookings (contact_id)',
            'CREATE INDEX inquiries_contact ON inquiries (contact_id)',
        ] as $sql) $pdo->exec($sql);
    };
    /* Version 9. How the customer would like to pay once the price is final, and where the
       invoice goes when that isn't the person who booked. */
    $bill_columns = ['pay_wish VARCHAR(12) NULL', 'bill_email VARCHAR(190) NULL', 'bill_address VARCHAR(400) NULL'];
    $bill_upgrade = function () use ($pdo, $bill_columns): void {
        foreach ($bill_columns as $col) $pdo->exec("ALTER TABLE bookings ADD COLUMN $col");
    };
    /* Version 10. Agreements are signed on the website: the customer's signature and how it
       was made, and the business's own signature (private_files, for signed in admins only).
       Orders from before keep the way they were agreed: nobody is asked to sign by itself. */
    $sign_columns = ['client_title VARCHAR(120) NULL', "client_sign $long NULL", 'sign_way VARCHAR(10) NULL', 'sign_ip VARCHAR(45) NULL', 'sign_agent VARCHAR(300) NULL',
        'signer_title VARCHAR(120) NULL', 'facts TEXT NULL', "file_pdf $long NULL"];
    $sign_upgrade = function () use ($pdo, $sign_columns, $long, $end): void {
        foreach ($sign_columns as $col) $pdo->exec("ALTER TABLE agreements ADD COLUMN $col");
        $pdo->exec("CREATE TABLE private_files (
            k VARCHAR(40) NOT NULL PRIMARY KEY,
            data $long,
            updated_at VARCHAR(19) NOT NULL
        )" . $end);
        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?)')->execute(['sign_since', $now]);
        $pdo->prepare("UPDATE automation_runs SET status = 'skipped', detail = ?, finished_at = ?, updated_at = ? WHERE automation = 'agreement_send' AND status = 'pending'")
            ->execute(['Not sent: agreements are now signed on the website. You can ask for a signature on the order.', $now, $now]);
    };
    /* Version 11: web development as a service of its own. kind: "web" on the service, and
       kept on each order. A package can be a starting price, with a monthly price for
       maintenance; web: what the customer said about the website and the meeting. */
    $january_upgrade = function () use ($pdo): void {
        require_once __DIR__ . '/seed.php';
        $pdo->exec('ALTER TABLE packages ADD COLUMN included_addons TEXT'); // ids of add ons, separated by commas
        catalog_included($pdo);
        documents_january($pdo);
    };
    $web_upgrade = function () use ($pdo): void {
        foreach (["services ADD COLUMN kind VARCHAR(10) NOT NULL DEFAULT 'shoot'", 'packages ADD COLUMN starting_at INT NOT NULL DEFAULT 0', 'packages ADD COLUMN monthly_cents INT NULL',
            "bookings ADD COLUMN kind VARCHAR(10) NOT NULL DEFAULT 'shoot'", 'bookings ADD COLUMN web TEXT NULL'] as $sql) $pdo->exec('ALTER TABLE ' . $sql);
        require_once __DIR__ . '/seed.php';
        web_start($pdo);
    };
    $email_log_indexes = [
        'CREATE INDEX email_log_status ON email_log (status, id)',
        'CREATE INDEX email_log_booking ON email_log (booking_id)',
    ];
    $money_indexes = [
        'CREATE INDEX invoices_booking ON invoices (booking_id)',
        'CREATE INDEX invoices_status ON invoices (status, due_on)',
        'CREATE INDEX payments_booking ON payments (booking_id)',
        'CREATE INDEX payments_invoice ON payments (invoice_id)',
    ];

    if ($exists) {
        $v = (int) $pdo->query("SELECT v FROM settings WHERE k = 'schema_version'")->fetchColumn();
        if ($v >= SCHEMA_VERSION) return;
        $pdo->beginTransaction();
        try {
            if ($v < 2) $pdo->exec($sessions);
            if ($v < 3) {
                foreach ($money as $t) $pdo->exec('CREATE TABLE ' . $t . $end);
                foreach ($money_indexes as $sql) $pdo->exec($sql);
                $pdo->exec("UPDATE bookings SET payment_status = 'pending' WHERE payment_status = 'invoice_sent'");
            }
            if ($v < 4) {
                $pdo->exec('CREATE TABLE ' . $email_log . $end);
                foreach ($email_log_indexes as $sql) $pdo->exec($sql);
            }
            if ($v < 5) {
                require_once __DIR__ . '/seed.php';
                catalog_sync($pdo);
            }
            if ($v < 6) {
                require_once __DIR__ . '/seed.php';
                foreach ($content as $t) $pdo->exec('CREATE TABLE ' . $t . $end);
                seed_documents($pdo);
                // the service's text now names virtual tours and floor plans, unless it was changed in the admin
                $pdo->prepare("UPDATE services SET description = ? WHERE slug = 'residential' AND description = ?")->execute([
                    'Photos, aerials, twilight shots, virtual tours and floor plans that help listings stand out.',
                    'Interiors, exteriors, aerials and twilight shots that help listings stand out.',
                ]);
            }
            if ($v < 7) {
                require_once __DIR__ . '/seed.php';
                $pay_upgrade();
                $has = $pdo->prepare('SELECT COUNT(*) FROM settings WHERE k = ?');
                foreach (PAY_DEFAULTS as $k => $val) {
                    $has->execute([$k]);
                    if (!(int) $has->fetchColumn()) $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?)')->execute([$k, $val]);
                }
                catalog_drop_aerials($pdo);
                remove_sample_records($pdo);
            }
            if ($v < 8) {
                require_once __DIR__ . '/seed.php';
                $crm_upgrade();
                crm_start($pdo);
            }
            if ($v < 9) $bill_upgrade();
            if ($v < 10) $sign_upgrade();
            if ($v < 11) $web_upgrade();
            if ($v < 12) {
                require_once __DIR__ . '/seed.php';
                catalog_december_29($pdo);
                $pdo->exec('ALTER TABLE services ADD COLUMN timed INT NOT NULL DEFAULT 1');
                $pdo->exec('ALTER TABLE packages ADD COLUMN book_rules TEXT');
                $pdo->exec('ALTER TABLE bookings ADD COLUMN block_minutes INT NULL');
                catalog_december_30($pdo);
                booking_rules_start($pdo);
            }
            if ($v < 13) {
                foreach (['totp VARCHAR(400)', 'totp_last INT NOT NULL DEFAULT 0', 'totp_codes TEXT'] as $col) $pdo->exec('ALTER TABLE admins ADD COLUMN ' . $col);
            }
            if ($v < 14) $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $resets . $end);
            if ($v < 15) remove_test_records($pdo);
            if ($v < 16) $january_upgrade();
            if ($v < 17) {
                require_once __DIR__ . '/seed.php';
                document_titles($pdo);
            }
            $pdo->prepare("UPDATE settings SET v = ? WHERE k = 'schema_version'")->execute([(string) SCHEMA_VERSION]);
            if ($pdo->inTransaction()) $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            // another request may have upgraded at the same moment
            if ((int) $pdo->query("SELECT v FROM settings WHERE k = 'schema_version'")->fetchColumn() < SCHEMA_VERSION) throw $e;
        }
        return;
    }

    $tables = [
        "settings (
            k VARCHAR(80) NOT NULL PRIMARY KEY,
            v TEXT
        )",
        "services (
            id $pk,
            slug VARCHAR(60) NOT NULL UNIQUE,
            name VARCHAR(120) NOT NULL,
            description TEXT,
            image VARCHAR(255),
            duration_minutes INT NOT NULL DEFAULT 120,
            timed INT NOT NULL DEFAULT 1,
            sort INT NOT NULL DEFAULT 0,
            active INT NOT NULL DEFAULT 1
        )",
        "categories (
            id $pk,
            slug VARCHAR(60) NOT NULL UNIQUE,
            service_id INT NOT NULL,
            title VARCHAR(160) NOT NULL,
            intro TEXT,
            sizes TEXT,
            cols INT NOT NULL DEFAULT 2,
            note_title VARCHAR(160),
            note_text VARCHAR(300),
            sort INT NOT NULL DEFAULT 0,
            active INT NOT NULL DEFAULT 1
        )",
        "packages (
            id $pk,
            category_id INT NOT NULL,
            title VARCHAR(160) NOT NULL,
            full_name VARCHAR(200) NOT NULL,
            price_cents INT NULL,
            tiers TEXT,
            bullets TEXT,
            duration_minutes INT NULL,
            book_rules TEXT,
            dark INT NOT NULL DEFAULT 0,
            sort INT NOT NULL DEFAULT 0,
            active INT NOT NULL DEFAULT 1
        )",
        "addons (
            id $pk,
            category_id INT NOT NULL,
            name VARCHAR(160) NOT NULL,
            note VARCHAR(200),
            price_cents INT NULL,
            tiers TEXT,
            sort INT NOT NULL DEFAULT 0,
            active INT NOT NULL DEFAULT 1
        )",
        "areas (
            id $pk,
            name VARCHAR(120) NOT NULL,
            zips TEXT,
            fee_cents INT NULL,
            sort INT NOT NULL DEFAULT 0,
            active INT NOT NULL DEFAULT 1
        )",
        "blocked_dates (
            id $pk,
            day VARCHAR(10) NOT NULL UNIQUE,
            reason VARCHAR(200)
        )",
        "bookings (
            id $pk,
            ref VARCHAR(20) NOT NULL UNIQUE,
            token VARCHAR(64) NOT NULL,
            service_id INT NULL,
            service_name VARCHAR(160) NOT NULL,
            package_id INT NULL,
            package_name VARCHAR(200),
            size_label VARCHAR(120),
            items TEXT,
            day VARCHAR(10) NOT NULL,
            start_time VARCHAR(5) NOT NULL,
            duration_minutes INT NOT NULL,
            block_minutes INT NULL,
            name VARCHAR(160) NOT NULL,
            email VARCHAR(190) NOT NULL,
            phone VARCHAR(40),
            company VARCHAR(160),
            street VARCHAR(200),
            unit VARCHAR(60),
            city VARCHAR(120),
            state VARCHAR(40),
            zip VARCHAR(10),
            details TEXT,
            area_name VARCHAR(120),
            subtotal_cents INT NULL,
            travel_fee_cents INT NULL,
            total_cents INT NULL,
            payment_method VARCHAR(20) NOT NULL,
            payment_status VARCHAR(20) NOT NULL DEFAULT 'unpaid',
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            hold_until VARCHAR(19),
            stripe_session_id VARCHAR(120),
            stripe_invoice_id VARCHAR(120),
            invoice_url VARCHAR(500),
            invoice_pdf VARCHAR(500),
            paid_at VARCHAR(19),
            admin_notes TEXT,
            created_at VARCHAR(19) NOT NULL,
            updated_at VARCHAR(19) NOT NULL
        )",
        "inquiries (
            id $pk,
            name VARCHAR(160) NOT NULL,
            email VARCHAR(190) NOT NULL,
            phone VARCHAR(40),
            service VARCHAR(160),
            message TEXT,
            status VARCHAR(20) NOT NULL DEFAULT 'new',
            ip VARCHAR(45),
            created_at VARCHAR(19) NOT NULL
        )",
        "admins (
            id $pk,
            email VARCHAR(190) NOT NULL UNIQUE,
            name VARCHAR(120),
            password_hash VARCHAR(255) NOT NULL,
            created_at VARCHAR(19) NOT NULL,
            last_login VARCHAR(19),
            totp VARCHAR(400),
            totp_last INT NOT NULL DEFAULT 0,
            totp_codes TEXT
        )",
        "events (
            id $pk,
            booking_id INT NULL,
            type VARCHAR(40) NOT NULL,
            message TEXT,
            created_at VARCHAR(19) NOT NULL
        )",
        "stripe_events (
            id VARCHAR(120) NOT NULL PRIMARY KEY,
            received_at VARCHAR(19) NOT NULL
        )",
        "hits (
            bucket VARCHAR(120) NOT NULL,
            at INT NOT NULL
        )",
    ];

    $pdo->beginTransaction();
    try {
        foreach (array_merge($tables, $money, [$email_log, $resets], $content) as $t) $pdo->exec('CREATE TABLE ' . $t . $end);
        $pdo->exec($sessions);
        foreach (array_merge($money_indexes, $email_log_indexes) as $sql) $pdo->exec($sql);
        $pdo->exec('CREATE INDEX bookings_day ON bookings (day)');
        $pdo->exec('CREATE INDEX bookings_status ON bookings (status, payment_status)');
        $pdo->exec('CREATE INDEX events_booking ON events (booking_id)');
        $pdo->exec('CREATE INDEX hits_bucket ON hits (bucket, at)');
        $pay_upgrade();
        $crm_upgrade();
        $bill_upgrade();
        require_once __DIR__ . '/seed.php';
        seed($pdo);
        seed_documents($pdo);
        crm_start($pdo);
        $sign_upgrade();
        $web_upgrade();
        services_without_dates($pdo);
        booking_rules_start($pdo);
        $january_upgrade();
        $st = $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?)');
        $st->execute(['schema_version', (string) SCHEMA_VERSION]);
        if ($pdo->inTransaction()) $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/* The orders the owner's team placed on the live site to try it out, December 28 and 29,
   2026, with everything that belongs to them, and the emails, alerts and automation runs of
   that time. Asked for on December 31, 2026 ("I sent all of these for testing"). The orders
   are named, so an order that isn't on this list stays, with its emails and its customer. */
function remove_test_records(PDO $pdo): void
{
    $until = '2026-12-31 00:00:00'; // UTC
    $run = function (string $sql, array $args = []) use ($pdo): array { $st = $pdo->prepare($sql); $st->execute($args); return $st->columnCount() ? $st->fetchAll(PDO::FETCH_COLUMN) : []; };
    $ids = $run("SELECT id FROM bookings WHERE ref IN ('CDI-QNAHCK', 'CDI-XZMXEU', 'CDI-3GZFST', 'CDI-FEM2JP') AND paid_at IS NULL");
    foreach ($ids as $id) {
        foreach (['payments', 'invoices', 'agreements', 'events', 'alerts', 'automation_runs', 'email_log'] as $table) $run("DELETE FROM $table WHERE booking_id = ?", [(int) $id]);
        $run('DELETE FROM bookings WHERE id = ?', [(int) $id]);
    }
    $run("DELETE FROM inquiries WHERE created_at < ? AND LOWER(email) = 'media@completedroneimagery.com'", [$until]); // a message of random letters, from the business to itself
    foreach (['alerts', 'automation_runs', 'email_log', 'events'] as $table) $run("DELETE FROM $table WHERE created_at < ? AND (booking_id IS NULL OR booking_id NOT IN (SELECT id FROM bookings))", [$until]);
    $run('DELETE FROM contacts WHERE created_at < ? AND LOWER(email) NOT IN (SELECT LOWER(email) FROM bookings) AND LOWER(email) NOT IN (SELECT LOWER(email) FROM inquiries)', [$until]);
}

/* The four sample orders made while the system was being set up, with their invoices, the
   sample payment, their history and emails, and three document cards that never got a
   file. The client approved this list on December 28, 2026; it names each record, so
   nothing else can be removed. Ali's test order (CDI-QNAHCK, INV-2026-0004) stays. */
function remove_sample_records(PDO $pdo): void
{
    $samples = ['CDI-C6G96E' => null, 'CDI-HPRMFV' => 'INV-2026-0001', 'CDI-QQQJG3' => 'INV-2026-0002', 'CDI-MQFNFX' => 'INV-2026-0003'];
    $ids = [];
    foreach ($samples as $ref => $number) {
        $st = $pdo->prepare('SELECT id FROM bookings WHERE ref = ?');
        $st->execute([$ref]);
        $id = $st->fetchColumn();
        if ($id === false) continue;
        // an order that has any other invoice by now is no longer just a sample
        $st = $pdo->prepare('SELECT COUNT(*) FROM invoices WHERE booking_id = ? AND number <> ?');
        $st->execute([(int) $id, (string) $number]);
        if ((int) $st->fetchColumn() > 0) continue;
        $ids[] = (int) $id;
    }
    foreach ($ids as $id) {
        foreach (['payments', 'invoices', 'events', 'email_log'] as $table) $pdo->prepare("DELETE FROM $table WHERE booking_id = ?")->execute([$id]);
        $pdo->prepare('DELETE FROM bookings WHERE id = ?')->execute([$id]);
    }
    $pdo->exec("DELETE FROM documents WHERE slug IN ('creative-process', 'privacy-policy', 'terms-of-service') AND file_url IS NULL AND data IS NULL");
}
