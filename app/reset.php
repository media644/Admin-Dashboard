<?php
/* Forgot password, for the dashboard (admin/forgot.php). Three things have to be right
   before a new password can be chosen:
     1. a code of 8 digits, emailed to the address of the login. It works for 10 minutes,
        for 5 tries, once, and only in the browser that asked for it
     2. a second proof: the code of the authenticator app (or a backup code) when two step
        login is on, or else a code texted to the business's own phone when texts are
        connected
     3. a password that is long enough, new, and not easy to guess
   The page never says whether an address has a login. Afterwards every open login ends, and
   the owner of the login and the business both hear about it.

   When no email can arrive (nothing is connected yet, or the mailbox is lost), whoever
   runs the hosting can put a long phrase in ADMIN_RESET_KEY. It stands for both proofs,
   works once, and turns two step login off for that login. */
defined('CDI') || exit;

const RESET_SECONDS = 600;       // how long a code works
const RESET_TRIES = 5;           // wrong codes before it is thrown away
const RESET_SENDS = 3;           // text messages for one reset
const RESET_PASSWORD_SECONDS = 900; // to choose the new password, once everything is proved

function reset_mark(int $id, string $kind, string $code): string { return hash_hmac('sha256', $id . '|' . $kind . '|' . preg_replace('/\D/', '', $code), smtp_secret_key()); }

/* The reset this browser is in the middle of, or null. */
function reset_now(): ?array
{
    if (empty($_SESSION['reset']) || empty($_SESSION['reset_key'])) return null;
    $r = row('SELECT * FROM admin_resets WHERE id = ?', [(int) $_SESSION['reset']]);
    if (!$r || $r['stage'] === 'done' || !hash_equals($r['browser'], hash('sha256', (string) $_SESSION['reset_key'])) || (int) $r['until_at'] < time()) {
        unset($_SESSION['reset'], $_SESSION['reset_key']);
        return null;
    }
    return $r;
}

function reset_end(): void { unset($_SESSION['reset'], $_SESSION['reset_key']); }

function reset_open(?array $a, string $stage, array $more = []): int
{
    q('DELETE FROM admin_resets WHERE until_at < ?', [time() - 86400]);
    if ($a) q("UPDATE admin_resets SET stage = 'done' WHERE admin_id = ? AND stage <> 'done'", [(int) $a['id']]); // a new one ends the one before
    $key = bin2hex(random_bytes(24));
    $id = insert('admin_resets', $more + ['admin_id' => $a ? (int) $a['id'] : null, 'browser' => hash('sha256', $key), 'stage' => $stage, 'code' => null, 'tries' => 0, 'sends' => 0, 'until_at' => time() + RESET_SECONDS, 'ip' => client_ip(), 'created_at' => now_utc()]);
    session_regenerate_id(true);
    $_SESSION['reset'] = $id;
    $_SESSION['reset_key'] = $key;
    return $id;
}

/* Step 1. The same answer and the same page for every address; the email goes out after
   the page, so the time doesn't tell either. */
function reset_start(string $email): void
{
    $a = row('SELECT * FROM admins WHERE email = ?', [$email]);
    $code = str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    $id = reset_open($a, 'email');
    if (!$a) return;
    update('admin_resets', $id, ['code' => reset_mark($id, 'email', $code)]);
    $ip = client_ip();
    $agent = clean_line((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 160);
    register_shutdown_function(function () use ($a, $code, $ip, $agent) {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        $shown = substr($code, 0, 4) . ' ' . substr($code, 4);
        $say = ['Someone asked for a new password for the dashboard login ' . h($a['email']) . '. Type this code on the page that asked for it:',
            '<strong style="font-size:28px;letter-spacing:0.12em">' . $shown . '</strong>',
            'It works for 10 minutes, once. Never give it to anyone: nobody from us will ask you for it.',
            'Wasn\'t it you? Then do nothing. Your password stays as it is, and without this code nobody can change it.'];
        $rows = ['When' => local_stamp(now_utc()) . ' Eastern Time', 'Internet address' => $ip, 'Browser' => $agent ?: 'Unknown'];
        $plain = array_map(fn($s) => html_entity_decode(strip_tags($s), ENT_QUOTES, 'UTF-8'), $say);
        try {
            send_mail($a['email'], 'Your dashboard code', email_text('Your code for a new password', $plain, $rows), email_html('Your code for a new password', $say, $rows), null, [],
                ['kind' => 'account', 'type' => 'reset_code', 'secret' => $shown]);
        } catch (Throwable $e) { error_log('Reset code: ' . $e->getMessage()); }
    });
}

/* A wrong try costs one; after five the code is gone. True when the code was right. */
function reset_try(array $r, string $kind, string $code): bool
{
    // counted first, in one step: many guesses at once can't share a try
    if (q('UPDATE admin_resets SET tries = tries + 1 WHERE id = ? AND tries < ?', [(int) $r['id'], RESET_TRIES])->rowCount() < 1) return false;
    return (string) $r['code'] !== '' && hash_equals((string) $r['code'], reset_mark((int) $r['id'], $kind, $code));
}

/* What proves it a second time for this login: app, text or '' (nothing is set up). */
function reset_second(array $a): string { return twostep_on($a) ? 'app' : (sms_ready() && sms_owner_numbers() ? 'text' : ''); }

/* The email code was right: on to the second proof, or straight to the new password. */
function reset_next(array $r, array $a): void
{
    $how = reset_second($a);
    update('admin_resets', (int) $r['id'], ['stage' => $how === '' ? 'password' : $how, 'code' => null, 'tries' => 0, 'until_at' => time() + ($how === '' ? RESET_PASSWORD_SECONDS : RESET_SECONDS)]);
    if ($how === 'text') reset_text((int) $r['id']);
}

function reset_text(int $id): bool
{
    if (q('UPDATE admin_resets SET sends = sends + 1 WHERE id = ? AND sends < ?', [$id, RESET_SENDS])->rowCount() < 1) return false;
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    update('admin_resets', $id, ['code' => reset_mark($id, 'text', $code)]); // tries go on counting: a new text gives no new guesses
    $sent = false;
    foreach (sms_owner_numbers() as $to) {
        try { sms_send($to, setting('business_name', 'Complete Drone Imagery') . ': ' . substr($code, 0, 3) . ' ' . substr($code, 3) . ' is your code for a new dashboard password. Never share it. Not you? Ignore this text.'); $sent = true; }
        catch (Throwable $e) { error_log('Reset text: ' . $e->getMessage()); }
    }
    return $sent;
}

function reset_proved(array $r): void { update('admin_resets', (int) $r['id'], ['stage' => 'password', 'code' => null, 'tries' => 0, 'until_at' => time() + RESET_PASSWORD_SECONDS]); }

/* ---------- the hosting's key ---------- */
function reset_key_set(): bool
{
    $key = (string) cfg('ADMIN_RESET_KEY', '');
    return strlen($key) >= 20 && setting_now('reset_key_used') !== hash('sha256', $key);
}

function reset_by_key(string $email, string $given): bool
{
    $key = (string) cfg('ADMIN_RESET_KEY', '');
    if (!reset_key_set() || !hash_equals(hash('sha256', $key), hash('sha256', trim($given)))) return false;
    $a = row('SELECT * FROM admins WHERE email = ?', [$email]);
    if (!$a) return false;
    reset_open($a, 'password', ['by_key' => 1, 'until_at' => time() + RESET_PASSWORD_SECONDS]);
    return true;
}

/* ---------- the new password ---------- */
/* What is wrong with it, or ''. */
function password_problem(string $new, array $a): string
{
    if (strlen($new) < 12) return 'Use at least 12 characters.';
    if (strlen($new) > 200) return 'Use at most 200 characters.';
    $low = strtolower($new);
    if (count(array_unique(str_split($low))) < 6) return 'That is too easy to guess. Use more different letters and numbers.';
    foreach ([strstr($a['email'], '@', true), 'password', '123456', 'qwerty', 'completedrone', 'droneimagery', 'letmein', 'welcome1'] as $w) {
        if (strlen((string) $w) >= 4 && str_contains($low, strtolower((string) $w))) return 'That is too easy to guess: leave out your name, your business and words like “password”.';
    }
    if (password_verify($new, $a['password_hash'])) return 'That is your old password. Choose a new one.';
    return '';
}

function reset_finish(array $r, array $a, string $new): void
{
    if (q("UPDATE admin_resets SET stage = 'done' WHERE id = ? AND stage = 'password'", [(int) $r['id']])->rowCount() < 1) throw new InvalidArgumentException('This was finished already. Start again if you need another password.');
    update('admins', (int) $a['id'], ['password_hash' => password_hash($new, PASSWORD_DEFAULT)] + ((int) $r['by_key'] ? ['totp' => null, 'totp_codes' => null] : [])); // every open login ends with it (admin())
    if ((int) $r['by_key']) save_setting('reset_key_used', hash('sha256', (string) cfg('ADMIN_RESET_KEY', '')));
    reset_end();
    session_regenerate_id(true);
    log_event(null, 'admin', 'The password of ' . $a['email'] . ' was changed with Forgot password' . ((int) $r['by_key'] ? ' and the key from the hosting' : '') . ', from ' . client_ip() . '.');
    $say = ['The password of the dashboard login ' . h($a['email']) . ' was just changed with “Forgot password?”. Everyone who was logged in with it is out now.' . ((int) $r['by_key'] ? ' The key from the hosting was used, so two step login is off: turn it on again in Settings.' : ''),
        '<strong>Wasn\'t it you?</strong> Use “Forgot password?” yourself right away, change the password of this mailbox, and check the logins in Settings.'];
    $rows = ['When' => local_stamp(now_utc()) . ' Eastern Time', 'Internet address' => client_ip()];
    $plain = array_map(fn($s) => html_entity_decode(strip_tags($s), ENT_QUOTES, 'UTF-8'), $say);
    register_shutdown_function(function () use ($a, $say, $plain, $rows) {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        try { send_mail($a['email'], 'Your dashboard password was changed', email_text('Your password was changed', $plain, $rows), email_html('Your password was changed', $say, $rows), null, [], ['kind' => 'account', 'type' => 'reset_done']); }
        catch (Throwable $e) { error_log('Reset notice: ' . $e->getMessage()); }
        try {
            $others = array_diff(notify_recipients(), [strtolower($a['email'])]);
            if ($others) notify_admin_change('admin_account', 'Dashboard password changed: ' . $a['email'], 'A dashboard password was changed', 'Forgot password', ['Password changed for ' . $a['email'] . ' with a code. If nobody in your team did this, check the admin logins.'], 'settings.php');
        } catch (Throwable $e) { error_log('Reset alert: ' . $e->getMessage()); }
    });
}
