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
    $dsn = (string) cfg('DB_DSN', 'sqlite:' . ROOT . '/storage/cdi.sqlite');
    $pdo = new PDO($dsn, (string) cfg('DB_USER', ''), (string) cfg('DB_PASS', ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if (db_driver($pdo) === 'sqlite') {
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');
    } else {
        $pdo->exec("SET time_zone = '+00:00'");
    }
    require_once __DIR__ . '/db.php';
    migrate($pdo);
    return $pdo;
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
    $d = $cents / 100;
    return '$' . number_format($d, ($always_cents || $cents % 100) ? 2 : 0);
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

function app_url(string $path = ''): string
{
    $base = rtrim((string) cfg('APP_URL', ''), '/');
    if ($base === '' && isset($_SERVER['HTTP_HOST'])) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $base = ($https ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'];
    }
    return $base . '/' . ltrim($path, '/');
}

/* ---- requests ---- */
function is_post(): bool { return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; }

function body_json(): array
{
    $raw = file_get_contents('php://input') ?: '';
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function client_ip(): string { return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); }

/* Allows at most $max hits per $seconds for one visitor and bucket. */
function rate_limited(string $bucket, int $max, int $seconds): bool
{
    $key = substr($bucket . ':' . client_ip(), 0, 120);
    $since = time() - $seconds;
    q('DELETE FROM hits WHERE at < ?', [time() - 86400]);
    $n = (int) row('SELECT COUNT(*) AS n FROM hits WHERE bucket = ? AND at >= ?', [$key, $since])['n'];
    if ($n >= $max) return true;
    q('INSERT INTO hits (bucket, at) VALUES (?, ?)', [$key, time()]);
    return false;
}

/* Public forms are only accepted from this site. */
function same_origin(): bool
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
    if ($origin === '') return true; // some browsers send neither on same site requests
    $host = parse_url($origin, PHP_URL_HOST);
    return $host !== null && $host === parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
}

/* ---- sessions (admin only) ---- */
function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('cdi_admin');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

function csrf_token(): string
{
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

function log_event(?int $booking_id, string $type, string $message): void
{
    insert('events', ['booking_id' => $booking_id, 'type' => $type, 'message' => mb_substr($message, 0, 1000), 'created_at' => now_utc()]);
}

