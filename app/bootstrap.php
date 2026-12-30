<?php
/* Shared start for every PHP page and API: settings, database, sessions and small
   helpers. Files in app/ can't be opened from the web (app/.htaccess), and each one
   also refuses to run unless this file loaded it. */
declare(strict_types=1);

define('CDI', true);
define('ROOT', dirname(__DIR__));

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

/* ---- settings from the environment or app/config.php ---- */
function cfg(string $key, $default = null)
{
    static $file = null;
    if ($file === null) {
        $path = __DIR__ . '/config.php';
        $file = is_file($path) ? (array) require $path : [];
    }
    $env = getenv($key);
    if ($env !== false && $env !== '') return $env;
    if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') return $_SERVER[$key];
    return array_key_exists($key, $file) ? $file[$key] : $default;
}

date_default_timezone_set('America/New_York'); // business time; replaced by the saved setting below

/* ---- database ---- */
function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    [$dsn, $user, $pass] = db_settings();
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    // Postgres: one trip to the database for a query instead of three (prepare, run, forget).
    // The values still travel apart from the SQL.
    if (str_starts_with($dsn, 'pgsql:')) $options[PDO::PGSQL_ATTR_DISABLE_PREPARES] = true;
    $pdo = new PDO($dsn, $user, $pass, $options);
    $driver = db_driver($pdo);
    if ($driver === 'sqlite') {
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');
    } elseif ($driver === 'pgsql') {
        $pdo->exec("SET TIME ZONE 'UTC'");
    } else {
        $pdo->exec("SET time_zone = '+00:00'");
    }
    require_once __DIR__ . '/db.php';
    migrate($pdo);
    return $pdo;
}

/* Which database: DB_DSN (MySQL or SQLite), or a Postgres address such as the
   DATABASE_URL that Vercel's Postgres (Neon) adds to the project. */
function db_settings(): array
{
    $dsn = (string) cfg('DB_DSN', '');
    if ($dsn !== '') return [$dsn, (string) cfg('DB_USER', ''), (string) cfg('DB_PASS', '')];
    foreach (['DATABASE_URL_UNPOOLED', 'POSTGRES_URL_NON_POOLING', 'DATABASE_URL', 'POSTGRES_URL'] as $key) {
        $url = (string) cfg($key, '');
        if ($url !== '') return pg_settings($url);
    }
    return ['sqlite:' . ROOT . '/storage/cdi.sqlite', '', ''];
}

function pg_settings(string $url): array
{
    $p = parse_url($url);
    if (!$p || !in_array($p['scheme'] ?? '', ['postgres', 'postgresql'], true) || empty($p['host'])) {
        throw new RuntimeException('The database address is not a Postgres address.');
    }
    parse_str($p['query'] ?? '', $opt);
    $parts = ['host=' . $p['host'], 'port=' . ($p['port'] ?? 5432), 'dbname=' . ltrim($p['path'] ?? '', '/'), 'sslmode=' . ($opt['sslmode'] ?? 'require')];
    return ['pgsql:' . implode(';', $parts), rawurldecode($p['user'] ?? ''), rawurldecode($p['pass'] ?? '')];
}

function db_driver(?PDO $pdo = null): string
{
    return ($pdo ?? db())->getAttribute(PDO::ATTR_DRIVER_NAME);
}

function q(string $sql, array $args = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st;
}

function row(string $sql, array $args = []): ?array
{
    $r = q($sql, $args)->fetch();
    return $r === false ? null : $r;
}

function rows(string $sql, array $args = []): array
{
    return q($sql, $args)->fetchAll();
}

function insert(string $table, array $data): int
{
    $cols = array_keys($data);
    $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')';
    if (db_driver() === 'pgsql') {
        // Postgres has no "last id" for tables without a numbered id column
        if (in_array($table, ['settings', 'stripe_events', 'sessions', 'hits', 'email_templates'], true)) { q($sql, array_values($data)); return 0; }
        return (int) q($sql . ' RETURNING id', array_values($data))->fetchColumn();
    }
    q($sql, array_values($data));
    return (int) db()->lastInsertId();
}

function update(string $table, int $id, array $data): void
{
    $sets = implode(', ', array_map(fn($c) => "$c = ?", array_keys($data)));
    q("UPDATE $table SET $sets WHERE id = ?", array_merge(array_values($data), [$id]));
}

/* ---- business settings (stored in the database, edited in the admin) ---- */
function settings(): array
{
    static $all = null;
    if ($all === null) {
        $all = [];
        foreach (rows('SELECT k, v FROM settings') as $r) $all[$r['k']] = $r['v'];
    }
    return $all;
}

function setting(string $key, $default = '')
{
    $all = settings();
    return array_key_exists($key, $all) ? $all[$key] : $default;
}

/* A setting as saved right now (setting() keeps what it read at the start of the request). */
function setting_now(string $key, string $default = ''): string
{
    $r = row('SELECT v FROM settings WHERE k = ?', [$key]);
    return $r ? (string) $r['v'] : $default;
}

function save_setting(string $key, string $value): void
{
    if (row('SELECT k FROM settings WHERE k = ?', [$key])) q('UPDATE settings SET v = ? WHERE k = ?', [$value, $key]);
    else q('INSERT INTO settings (k, v) VALUES (?, ?)', [$key, $value]);
}

function business_tz(): DateTimeZone
{
    static $tz = null;
    if (!$tz) {
        try { $tz = new DateTimeZone((string) setting('timezone', 'America/New_York')); }
        catch (Exception $e) { $tz = new DateTimeZone('America/New_York'); }
        date_default_timezone_set($tz->getName());
    }
    return $tz;
}

function now_local(): DateTimeImmutable { return new DateTimeImmutable('now', business_tz()); }
function now_utc(): string { return gmdate('Y-m-d H:i:s'); }

/* ---- output ---- */
function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function money(?int $cents, bool $always_cents = false): string
{
    if ($cents === null) return 'To be confirmed';
    $d = abs($cents) / 100;
    return ($cents < 0 ? '-$' : '$') . number_format($d, ($always_cents || $cents % 100) ? 2 : 0);
}

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $message, int $code = 400, array $extra = []): void
{
    json_out(['ok' => false, 'error' => $message] + $extra, $code);
}

/* Behind a proxy that sets the forwarded headers itself (Vercel), TRUST_PROXY=1 lets
   them count. On ordinary hosting leave it off: visitors could fake those headers. */
function trust_proxy(): bool { return (string) cfg('TRUST_PROXY', '') === '1'; }

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
    return trust_proxy() && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/* This system's own address (admin, API, Stripe webhook). */
function app_url(string $path = ''): string
{
    $base = rtrim((string) cfg('APP_URL', ''), '/');
    if ($base === '' && isset($_SERVER['HTTP_HOST'])) $base = (is_https() ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'];
    return $base . '/' . ltrim($path, '/');
}

/* The public website's address (booking pages), when it lives somewhere else. */
function site_url(string $path = ''): string
{
    $base = rtrim((string) cfg('SITE_URL', ''), '/');
    return $base === '' ? app_url($path) : $base . '/' . ltrim($path, '/');
}

function origin_of(string $url): string
{
    $p = parse_url($url);
    if (!$p || empty($p['scheme']) || empty($p['host'])) return '';
    return strtolower($p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : ''));
}

/* Websites allowed to use the API from the browser: SITE_URL, APP_URL and
   ALLOWED_ORIGINS (comma separated; * matches part of a name, for preview links). */
function origin_allowed(string $origin): bool
{
    $origin = strtolower(rtrim($origin, '/'));
    if ($origin === '') return false;
    $list = array_filter(array_map('trim', explode(',', (string) cfg('ALLOWED_ORIGINS', ''))));
    foreach ([(string) cfg('SITE_URL', ''), (string) cfg('APP_URL', '')] as $u) if ($u !== '') $list[] = origin_of($u);
    foreach ($list as $allowed) {
        $allowed = strtolower(rtrim($allowed, '/'));
        if ($allowed === $origin) return true;
        if (str_contains($allowed, '*')) {
            $re = '#^' . str_replace('\\*', '[a-z0-9-]*', preg_quote($allowed, '#')) . '$#';
            if (preg_match($re, $origin)) return true;
        }
    }
    return false;
}

/* ---- requests ---- */
function is_post(): bool { return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; }

function body_json(): array
{
    $raw = file_get_contents('php://input') ?: '';
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function client_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (trust_proxy()) {
        $fwd = trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
        if (filter_var($fwd, FILTER_VALIDATE_IP)) $ip = $fwd;
    }
    return substr($ip, 0, 45);
}

/* The visitor's address for counting. A home or phone has a whole block of IPv6 addresses
   (a /64) to pick from, so that block counts as one. */
function ip_group(): string
{
    $ip = client_ip();
    $raw = str_contains($ip, ':') ? inet_pton($ip) : false;
    return $raw === false ? $ip : bin2hex(substr($raw, 0, 8));
}

/* Allows at most $max hits per $seconds for one visitor and bucket, or with $who for one
   account, wherever the visitor is. */
function rate_limited(string $bucket, int $max, int $seconds, string $who = ''): bool
{
    $key = substr($bucket . ':' . ($who === '' ? ip_group() : substr(hash('sha256', $who), 0, 32)), 0, 120);
    $since = time() - $seconds;
    q('DELETE FROM hits WHERE at < ?', [time() - 86400]);
    $n = (int) row('SELECT COUNT(*) AS n FROM hits WHERE bucket = ? AND at >= ?', [$key, $since])['n'];
    if ($n >= $max) return true;
    q('INSERT INTO hits (bucket, at) VALUES (?, ?)', [$key, time()]);
    return false;
}

/* Public forms are only accepted from this site, or from the website when it lives
   at another address (see origin_allowed). */
function same_origin(): bool
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
    if ($origin === '') return true; // some browsers send neither on same site requests
    $host = parse_url($origin, PHP_URL_HOST);
    if ($host !== null && $host === parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) return true;
    return origin_allowed(origin_of($origin));
}

/* ---- sessions (admin only) ---- */
/* Sessions are kept in the database, so a login works on every server instance
   (Vercel runs several, and their files aren't shared). */
final class DbSessions implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    private array $found = []; // PHP asks whether a session exists right before it reads it: one query for both

    public function validateId(string $id): bool
    {
        $r = row('SELECT data FROM sessions WHERE id = ?', [$id]);
        $this->found = $r ? [$id => (string) $r['data']] : [];
        return (bool) $r;
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        q('UPDATE sessions SET at = ? WHERE id = ?', [time(), $id]);
        return true;
    }

    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }

    public function read(string $id): string|false
    {
        if (isset($this->found[$id])) {
            $data = $this->found[$id];
            $this->found = [];
            return $data;
        }
        $r = row('SELECT data FROM sessions WHERE id = ?', [$id]);
        return $r ? (string) $r['data'] : '';
    }

    public function write(string $id, string $data): bool
    {
        if (q('UPDATE sessions SET data = ?, at = ? WHERE id = ?', [$data, time(), $id])->rowCount() > 0) return true;
        try { q('INSERT INTO sessions (id, data, at) VALUES (?, ?, ?)', [$id, $data, time()]); }
        catch (PDOException $e) { /* already there and unchanged (MySQL counts that as no rows) */ }
        return true;
    }

    public function destroy(string $id): bool
    {
        q('DELETE FROM sessions WHERE id = ?', [$id]);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        return q('DELETE FROM sessions WHERE at < ?', [time() - $max_lifetime])->rowCount();
    }
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    db(); // tables first
    ini_set('session.gc_maxlifetime', '28800'); // longer than the admin's 4 hour idle limit
    ini_set('session.use_strict_mode', '1');
    session_set_save_handler(new DbSessions(), true);
    session_name('cdi_admin');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

function csrf_token(): string
{
    if (!empty($_SESSION['csrf'])) return $_SESSION['csrf'];
    start_session();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'; }

function csrf_ok(): bool
{
    start_session();
    $sent = (string) ($_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF'] ?? ''));
    return !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $sent);
}

/* Work for after the page was sent, so nobody waits for an email server. The session is
   saved first: the browser may already ask for the next page while this still runs. */
function after_page(callable $do): void
{
    register_shutdown_function(function () use ($do) {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        $do();
    });
}

/* ---- small things ---- */
function random_code(int $len = 6): string
{
    $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // no 0/O, 1/I/L
    $out = '';
    for ($i = 0; $i < $len; $i++) $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    return $out;
}

function clean(?string $s, int $max = 500): string
{
    $s = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $s) ?? '');
    return mb_substr($s, 0, $max);
}

function valid_email(string $e): bool { return (bool) filter_var($e, FILTER_VALIDATE_EMAIL); }

function log_event(?int $booking_id, string $type, string $message): int
{
    return insert('events', ['booking_id' => $booking_id, 'type' => $type, 'message' => mb_substr($message, 0, 1000), 'created_at' => now_utc()]);
}

