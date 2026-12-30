<?php
/* Two step login for the dashboard: after the password, a 6 digit code from an app on the
   owner's phone (Google Authenticator, Microsoft Authenticator, Apple Passwords and so on).
   Each login turns it on for itself in Settings. The shared secret is kept locked
   (secret_lock), each code works once, and ten backup codes, kept as fingerprints only,
   are for the day the phone is lost. */
defined('CDI') || exit;

const TOTP_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function totp_new_secret(): string
{
    $out = '';
    foreach (str_split(random_bytes(32)) as $c) $out .= TOTP_ALPHABET[ord($c) & 31];
    return $out;
}

function totp_code(string $secret, int $step): string
{
    $bits = '';
    foreach (str_split($secret) as $c) $bits .= str_pad(decbin((int) strpos(TOTP_ALPHABET, $c)), 5, '0', STR_PAD_LEFT);
    $key = '';
    foreach (str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8) as $b) $key .= chr(bindec($b));
    $h = hash_hmac('sha1', pack('J', $step), $key, true);
    $n = unpack('N', substr($h, ord($h[19]) & 15, 4))[1] & 0x7fffffff;
    return str_pad((string) ($n % 1000000), 6, '0', STR_PAD_LEFT);
}

/* The time step the code belongs to, or 0. A phone's clock may be half a minute off. */
function totp_step(string $secret, string $code, int $after = 0): int
{
    $now = intdiv(time(), 30);
    $found = 0;
    foreach ([-1, 0, 1] as $d) if (hash_equals(totp_code($secret, $now + $d), $code) && $now + $d > $after) $found = $now + $d;
    return $found;
}

function totp_uri(string $secret, string $email): string
{
    $name = (string) setting('business_name', 'Dashboard');
    return 'otpauth://totp/' . rawurlencode($name . ':' . $email) . '?secret=' . $secret . '&issuer=' . rawurlencode($name);
}

function twostep_on(array $a): bool { return (string) ($a['totp'] ?? '') !== ''; }

/* Ten codes to keep on paper. Returns them once; only their fingerprints are saved. */
function backup_codes_new(int $id): array
{
    $codes = [];
    for ($i = 0; $i < 10; $i++) $codes[] = random_code(5) . ' ' . random_code(5);
    update('admins', $id, ['totp_codes' => json_encode(array_map('backup_mark', $codes))]);
    return $codes;
}

function backup_mark(string $code): string { return hash('sha256', 'backup ' . strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code))); }

/* Checks the code of the second step, and uses it up. */
function twostep_check(array $a, string $given): bool
{
    $digits = preg_replace('/\s/', '', $given);
    if (preg_match('/^\d{6}$/', $digits)) {
        $secret = secret_unlock((string) $a['totp']);
        $step = $secret === null ? 0 : totp_step($secret, $digits, (int) $a['totp_last']);
        // the same code sent twice at once counts once
        return $step > 0 && q('UPDATE admins SET totp_last = ? WHERE id = ? AND totp_last < ?', [$step, (int) $a['id'], $step])->rowCount() > 0;
    }
    $left = json_decode((string) $a['totp_codes'], true) ?: [];
    $at = array_search(backup_mark($given), $left, true);
    if ($at === false) return false;
    unset($left[$at]);
    return q('UPDATE admins SET totp_codes = ? WHERE id = ? AND totp_codes = ?', [json_encode(array_values($left)), (int) $a['id'], $a['totp_codes']])->rowCount() > 0;
}
