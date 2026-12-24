<?php
/* Database tables. They are created on the first request, from this file, on MySQL,
   Postgres or SQLite, and filled with the current services and prices (app/seed.php). Money is
   stored in cents. Booking dates and times are in business time (Eastern); the
   created and updated stamps are UTC. */
defined('CDI') || exit;

const SCHEMA_VERSION = 6; // 2: sessions table, 3: invoices and payments, 4: email log, 5: December 2026 price sheet, 6: website text and documents

function migrate(PDO $pdo): void
{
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
            last_login VARCHAR(19)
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
        foreach (array_merge($tables, $money, [$email_log], $content) as $t) $pdo->exec('CREATE TABLE ' . $t . $end);
        $pdo->exec($sessions);
        foreach (array_merge($money_indexes, $email_log_indexes) as $sql) $pdo->exec($sql);
        $pdo->exec('CREATE INDEX bookings_day ON bookings (day)');
        $pdo->exec('CREATE INDEX bookings_status ON bookings (status, payment_status)');
        $pdo->exec('CREATE INDEX events_booking ON events (booking_id)');
        $pdo->exec('CREATE INDEX hits_bucket ON hits (bucket, at)');
        require_once __DIR__ . '/seed.php';
        seed($pdo);
        seed_documents($pdo);
        $st = $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?)');
        $st->execute(['schema_version', (string) SCHEMA_VERSION]);
        if ($pdo->inTransaction()) $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
