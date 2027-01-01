<?php
/* Sends email. MAIL_TRANSPORT sets how:
     smtp  a mail server (Google Workspace, the hosting account, or a sending service)
     mail  PHP's built in mail() on the hosting account
     log   writes each email to storage/mail instead of sending it (testing)
   Every email is also written to the email_log table with what happened to it, so the
   admin can see failed emails and send them again (admin/notifications.php). A failed
   email never stops a booking: send_mail() returns false and the error is logged. */
defined('CDI') || exit;

/* $to: one address, or several separated by commas.
   $files: attachments, each [file name, MIME type, contents].
   $meta (all optional):
     kind       customer, alert or test (what the log shows)
     type       what the email is about, e.g. confirmation, invoice, booking_new
     key        a name for the event; an email with a key that was already sent isn't sent again
     booking_id the booking it's about
     files_ref  how to make the attachments again for a retry, e.g. ['invoice' => 12] (mail_files)
     secret     words that are in the email but never in the log, like a code. Such an email
                isn't sent again by itself
     log_id     (internal) the log row of an email being sent again */
function send_mail(string $to, string $subject, string $text, ?string $html = null, ?string $reply_to = null, array $files = [], array $meta = []): bool
{
    $list = mail_recipients($to);
    $from = mail_from();
    if (!$reply_to && ($office = (string) setting('email', '')) !== '' && strcasecmp($office, $from) !== 0 && valid_email($office)) $reply_to = $office; // answers reach the business, whichever account sends
    $from_name = (string) cfg('MAIL_FROM_NAME', setting('business_name', ''));
    if (!$list) return false;

    // the same event is emailed once
    $log_id = (int) ($meta['log_id'] ?? 0);
    if (!$log_id && !empty($meta['key'])) {
        $old = mail_log_by_key((string) $meta['key']);
        if ($old && !mail_log_retryable($old)) {
            mail_last_id((int) $old['id']);
            return in_array($old['status'], ['sent', 'saved'], true);
        }
        if ($old) $log_id = (int) $old['id'];
    }
    if ($log_id) mail_log_retry_start($log_id);
    else {
        $log_id = mail_log_start($list, $subject, $text, $html, $reply_to, $meta);
        if ($log_id < 0) return true; // another request is sending this same event right now
    }
    mail_last_id($log_id);

    $error = '';
    $ok = false;
    try {
        if (!valid_email($from)) throw new RuntimeException('No sender address. Set MAIL_FROM, or the business email in Settings.');
        [$headers, $body] = mail_build($from, $from_name, $list, $subject, $text, $html, $reply_to, $files);
        $transport = (string) cfg('MAIL_TRANSPORT', 'log');
        if ($transport === 'smtp') $ok = smtp_send($from, $list, $headers, $body);
        elseif ($transport === 'mail') {
            $extra = $headers;
            unset($extra['To'], $extra['Subject']);
            $lines = [];
            foreach ($extra as $k => $v) $lines[] = "$k: $v";
            $ok = mail(implode(', ', $list), $headers['Subject'], $body, implode("\r\n", $lines), '-f' . $from);
            if (!$ok) $error = 'The server\'s mail() refused the message.';
        } else {
            $ok = log_mail($headers, $body);
            if (!$ok) $error = 'Could not save the email to storage/mail.';
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
        error_log('Mail to ' . implode(', ', $list) . ' failed: ' . $error);
    }
    mail_log_finish($log_id, $ok, $error);
    return $ok;
}

/* The email_log row of the last email, for the automation that sent it. */
function mail_last_id(?int $set = null): int
{
    static $id = 0;
    if ($set !== null) $id = $set;
    return $id;
}

/* The attachments a $files_ref stands for, made fresh: an invoice as it is now, documents
   from the Documents page, a signed agreement. Stops before 18 MB, which mail servers take. */
function mail_files(?array $ref): array
{
    $files = [];
    if (!empty($ref['invoice'])) {
        $inv = invoice_by_id((int) $ref['invoice']);
        $b = $inv ? booking_by_id((int) $inv['booking_id']) : null;
        if ($inv && $b) $files[] = invoice_attachment($inv, $b);
    }
    if (!empty($ref['agreement'])) $files = array_merge($files, agreement_files((int) $ref['agreement']));
    foreach ($ref['docs'] ?? [] as $id) if ($doc = document_file((int) $id)) $files[] = $doc;
    $size = 0;
    return array_values(array_filter($files, function ($f) use (&$size) { $size += strlen($f[2]); return $size <= 18 * 1048576; }));
}

/* The addresses in a list like "a@x.com, b@y.com", checked and without repeats. */
function mail_recipients(string $to): array
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', strtolower($to), -1, PREG_SPLIT_NO_EMPTY) as $e) {
        if (valid_email($e) && !in_array($e, $out, true)) $out[] = $e;
    }
    return $out;
}

function mail_build(string $from, string $from_name, array $list, string $subject, string $text, ?string $html, ?string $reply_to, array $files): array
{
    $boundary = 'b_' . bin2hex(random_bytes(12));
    $domain = substr(strrchr($from, '@'), 1) ?: 'localhost';
    $headers = [
        'Date' => date(DATE_RFC2822),
        'From' => mail_address($from, $from_name),
        'To' => implode(', ', $list),
        'Subject' => mail_header_text($subject),
        'Message-ID' => '<' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
        'MIME-Version' => '1.0',
    ];
    if ($reply_to && valid_email($reply_to)) $headers['Reply-To'] = $reply_to;

    if ($html === null) {
        $headers['Content-Type'] = 'text/plain; charset=UTF-8';
        $headers['Content-Transfer-Encoding'] = 'quoted-printable';
        $body = quoted_printable_encode(normalize_newlines($text));
    } else {
        $headers['Content-Type'] = 'multipart/alternative; boundary="' . $boundary . '"';
        $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode(normalize_newlines($text))
            . "\r\n--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode(normalize_newlines($html))
            . "\r\n--$boundary--\r\n";
    }
    if ($files) {
        // the message so far becomes the first part, the files follow
        $mixed = 'm_' . bin2hex(random_bytes(12));
        $body = "--$mixed\r\nContent-Type: " . $headers['Content-Type'] . "\r\n"
            . (isset($headers['Content-Transfer-Encoding']) ? 'Content-Transfer-Encoding: ' . $headers['Content-Transfer-Encoding'] . "\r\n" : '')
            . "\r\n" . $body . "\r\n";
        unset($headers['Content-Transfer-Encoding']);
        $headers['Content-Type'] = 'multipart/mixed; boundary="' . $mixed . '"';
        foreach ($files as [$name, $type, $data]) {
            $name = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $name);
            $body .= "--$mixed\r\nContent-Type: $type; name=\"$name\"\r\nContent-Transfer-Encoding: base64\r\n"
                . "Content-Disposition: attachment; filename=\"$name\"\r\n\r\n" . chunk_split(base64_encode((string) $data), 76, "\r\n");
        }
        $body .= "--$mixed--\r\n";
    }
    return [$headers, $body];
}

/* Is email set up to really send? For the admin pages. */
function mail_status(): array
{
    $transport = (string) cfg('MAIL_TRANSPORT', 'log');
    $from = mail_from();
    if ($transport === 'smtp') {
        $missing = [];
        if ((string) cfg('SMTP_HOST', '') === '') $missing[] = 'SMTP_HOST';
        if (smtp_user() === '') $missing[] = 'SMTP_USER';
        $pass = smtp_pass_source();
        $host = (string) cfg('SMTP_HOST', '');
        $google = (bool) preg_match('/(^|\.)(gmail|google|googlemail)\.com$/i', $host);
        $notes = [];
        if ($missing) $notes[] = 'Add ' . implode(', ', $missing) . ' in the hosting environment.';
        if ($pass === '') $notes[] = 'Add the ' . ($google ? 'Google app password' : 'email password') . ' for ' . (smtp_user() ?: $from) . ' under Email account on the Notifications page.';
        if ($pass === 'unreadable') $notes[] = 'The saved email password can\'t be read any more (the server\'s secret changed). Paste it again under Email account on the Notifications page.';
        if ($notes) $notes[] = 'Until then emails are logged as failed and can be sent again.';
        if ($pass === '' || $pass === 'unreadable') $missing[] = 'SMTP_PASS';
        return [
            'ready' => !$missing && valid_email($from),
            'from' => $from,
            'how' => $google ? 'Google (Gmail SMTP)' : 'SMTP, ' . $host,
            'missing' => $missing,
            'pass' => $pass,
            'note' => implode(' ', $notes),
        ];
    }
    if ($transport === 'mail') return ['ready' => valid_email($from), 'from' => $from, 'how' => 'the server\'s mail()', 'missing' => [], 'note' => ''];
    return ['ready' => false, 'from' => $from, 'how' => 'saved on the server only (testing)', 'missing' => ['MAIL_TRANSPORT'],
        'note' => 'MAIL_TRANSPORT is "log", so emails are saved in storage/mail and not delivered. Set it to smtp to send them.'];
}

/* ---------- the email password ----------
   SMTP_PASS in the hosting environment wins. Without it, an admin can paste the app
   password on the Notifications page. It is checked with the mail server, then stored
   locked (AES-256-GCM) in the settings table. The key comes from a server secret that
   isn't in the database (APP_KEY, or else the database's own address and password), so
   a copy of the database alone doesn't reveal it. It is never shown again. */
function smtp_secret_key(): string
{
    $secret = (string) cfg('APP_KEY', '');
    if ($secret === '') $secret = implode('|', db_settings());
    return hash_hmac('sha256', 'cdi smtp password v1', $secret, true);
}

function secret_lock(string $pass): string
{
    $iv = random_bytes(12);
    $tag = '';
    $box = openssl_encrypt($pass, 'aes-256-gcm', smtp_secret_key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($box === false) throw new RuntimeException('Could not lock the password.');
    return 'v1:' . base64_encode($iv . $tag . $box);
}

function secret_unlock(string $stored): ?string
{
    if (!str_starts_with($stored, 'v1:')) return null;
    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false || strlen($raw) < 29) return null;
    $pass = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', smtp_secret_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $pass === false ? null : $pass;
}

/* Where the email password comes from: env, saved, unreadable or '' (none). */
/* The account that signs in to the mail server and sends: the one an admin connected on the
   Notifications page, or else SMTP_USER. With SMTP_PASS in the hosting, SMTP_USER counts. */
function smtp_user(): string
{
    if ((string) cfg('SMTP_PASS', '') === '') {
        try { $own = setting_now('smtp_user'); } catch (Throwable $e) { $own = ''; }
        if ($own !== '') return $own;
    }
    return (string) cfg('SMTP_USER', '');
}

/* The address emails come from. Google only sends as the account that signed in, so an
   account of one's own is also the sender. */
function mail_from(): string
{
    $user = smtp_user();
    if ((string) cfg('MAIL_TRANSPORT', 'log') === 'smtp' && $user !== (string) cfg('SMTP_USER', '') && valid_email($user)) return $user;
    return (string) cfg('MAIL_FROM', setting('email', ''));
}

function smtp_pass_source(): string
{
    if ((string) cfg('SMTP_PASS', '') !== '') return 'env';
    $stored = smtp_pass_stored();
    if ($stored === '') return '';
    return secret_unlock($stored) === null ? 'unreadable' : 'saved';
}

function smtp_password(): string
{
    $env = (string) cfg('SMTP_PASS', '');
    if ($env !== '') return $env;
    $stored = smtp_pass_stored();
    return $stored === '' ? '' : (string) secret_unlock($stored);
}

// read fresh each time: a password saved earlier in the same request counts at once
function smtp_pass_stored(): string
{
    try { return setting_now('smtp_pass_enc'); }
    catch (Throwable $e) { return ''; }
}

/* ---------- the email log ---------- */
function mail_log_by_key(string $key): ?array
{
    try { return row('SELECT * FROM email_log WHERE dedupe_key = ?', [$key]); }
    catch (Throwable $e) { return null; }
}

/* An email can be sent again when it failed, or when it got stuck sending (the request
   died part way) more than ten minutes ago. */
function mail_log_retryable(array $r): bool
{
    if ($r['status'] === 'failed') return true;
    return $r['status'] === 'sending' && $r['updated_at'] < gmdate('Y-m-d H:i:s', time() - 600);
}

/* Returns the new row's id, 0 if it couldn't be logged (the email is still sent), or -1
   when the key is already in the log (another request has the same event). */
function mail_log_start(array $list, string $subject, string $text, ?string $html, ?string $reply_to, array $meta): int
{
    try {
        return insert('email_log', [
            'kind' => mb_substr((string) ($meta['kind'] ?? 'other'), 0, 12),
            'type' => mb_substr((string) ($meta['type'] ?? 'email'), 0, 40),
            'dedupe_key' => empty($meta['key']) ? null : mb_substr((string) $meta['key'], 0, 190),
            'booking_id' => isset($meta['booking_id']) ? (int) $meta['booking_id'] : null,
            'recipient' => mb_substr(implode(', ', $list), 0, 500),
            'subject' => mb_substr($subject, 0, 300),
            'body_text' => mail_hide($text, $meta),
            'body_html' => $html === null ? null : mail_hide($html, $meta),
            'reply_to' => $reply_to && valid_email($reply_to) ? $reply_to : null,
            'files' => empty($meta['files_ref']) ? null : json_encode($meta['files_ref']),
            'status' => 'sending',
            'attempts' => empty($meta['secret']) ? 1 : 5, // the log's copy has no code, so it's of no use to send again
            'created_at' => now_utc(),
            'updated_at' => now_utc(),
        ]);
    } catch (PDOException $e) {
        if (!empty($meta['key']) && in_array((string) $e->getCode(), ['23000', '23505'], true)) return -1;
        error_log('Email log failed: ' . $e->getMessage());
        return 0;
    } catch (Throwable $e) {
        error_log('Email log failed: ' . $e->getMessage());
        return 0;
    }
}

function mail_hide(string $s, array $meta): string { return empty($meta['secret']) ? $s : str_replace([(string) $meta['secret'], str_replace(' ', '', (string) $meta['secret'])], '(not kept here)', $s); }

function mail_log_retry_start(int $id): void
{
    try { q("UPDATE email_log SET status = 'sending', attempts = attempts + 1, updated_at = ? WHERE id = ?", [now_utc(), $id]); }
    catch (Throwable $e) { error_log('Email log failed: ' . $e->getMessage()); }
}

function mail_log_finish(int $id, bool $ok, string $error): void
{
    if ($id <= 0) return;
    $status = !$ok ? 'failed' : ((string) cfg('MAIL_TRANSPORT', 'log') === 'log' ? 'saved' : 'sent');
    try {
        update('email_log', $id, [
            'status' => $status,
            'error' => $ok ? null : mb_substr($error !== '' ? $error : 'Not sent.', 0, 500),
            'sent_at' => $ok ? now_utc() : null,
            'updated_at' => now_utc(),
        ]);
        // the automation that sent it shows the same
        q('UPDATE automation_runs SET status = ?, error = ?, finished_at = ?, updated_at = ? WHERE email_id = ?',
            [$ok ? 'successful' : 'failed', $ok ? null : mb_substr($error !== '' ? $error : 'Not sent.', 0, 500), now_utc(), now_utc(), $id]);
    } catch (Throwable $e) {
        error_log('Email log failed: ' . $e->getMessage());
    }
}

/* Why a failed email is no longer worth sending, or ''. A reminder for a shoot that moved,
   a request for money that was paid. */
function mail_outdated(array $r, DateTimeImmutable $now): string
{
    $b = $r['booking_id'] ? booking_by_id((int) $r['booking_id']) : null;
    if (in_array($r['type'], ['booking_reminder', 'reminder_24h', 'reminder_1h', 'preshoot'], true)) {
        if (!$b || !in_array($b['status'], ['pending', 'confirmed'], true) || !has_day($b) || booking_starts($b) <= $now
            || ($r['type'] !== 'preshoot' && !str_ends_with((string) $r['dedupe_key'], $b['day'] . 'T' . $b['start_time']))) return 'Not sent again: the ' . ($b ? event_word($b) : 'shoot') . ' started, moved or was cancelled.';
    }
    if (in_array($r['type'], ['invoice_reminder', 'invoice_due', 'invoice_overdue'], true)) {
        $id = (int) (json_decode((string) $r['files'], true)['invoice'] ?? 0);
        $inv = $id ? invoice_by_id($id) : null;
        if (!$inv || $inv['status'] !== 'open' || !$b || $b['status'] === 'cancelled') return 'Not sent again: the invoice was paid or cancelled.';
    }
    if ($r['type'] === 'payment_failed' && !payment_still_failed($b)) return 'Not sent again: the payment was sorted out.';
    return '';
}

/* Sends a logged email again, to the same people with the same words. Its attachments are
   made again as they are now. */
function mail_retry(int $id): bool
{
    $r = row('SELECT * FROM email_log WHERE id = ?', [$id]);
    if (!$r || !mail_log_retryable($r) || $r['type'] === 'reset_code') return false;
    $files = mail_files(json_decode((string) $r['files'], true) ?: []);
    return send_mail($r['recipient'], $r['subject'], $r['body_text'], $r['body_html'], $r['reply_to'], $files, ['log_id' => (int) $r['id']]);
}

function mail_address(string $email, string $name = ''): string
{
    return $name === '' ? $email : mail_header_text($name) . ' <' . $email . '>';
}

function mail_header_text(string $s): string
{
    $s = str_replace(["\r", "\n"], ' ', $s);
    return preg_match('/[^\x20-\x7E]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
}

function normalize_newlines(string $s): string
{
    return str_replace(["\r\n", "\r", "\n"], "\r\n", $s);
}

function log_mail(array $headers, string $body): bool
{
    $dir = ROOT . '/storage/mail';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) $dir = sys_get_temp_dir() . '/cdi-mail'; // read only server
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $lines = [];
    foreach ($headers as $k => $v) $lines[] = "$k: $v";
    $name = $dir . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.eml';
    return file_put_contents($name, implode("\r\n", $lines) . "\r\n\r\n" . $body) !== false;
}

/* Signs in to the mail server with $pass and stops there: checks a password before
   it's saved. Throws with the reason when the sign in fails. */
function smtp_login_test(string $pass, ?string $user = null): void
{
    smtp_send('', [], [], '', $pass, $user);
}

/* $pass is only given by smtp_login_test(); then nothing is sent. */
function smtp_send(string $from, array $to, array $headers, string $body, ?string $pass = null, ?string $as = null): bool
{
    $login_only = $pass !== null;
    $host = (string) cfg('SMTP_HOST', '');
    $port = (int) cfg('SMTP_PORT', 587);
    $secure = strtolower((string) cfg('SMTP_SECURE', 'tls'));
    $user = $login_only && $as !== null ? $as : smtp_user();
    $pass = $pass ?? smtp_password();
    // Google shows app passwords in groups of four; the spaces aren't part of it
    if (preg_match('/(^|\.)(gmail|google|googlemail)\.com$/i', $host)) $pass = preg_replace('/\s+/', '', $pass);
    if ($host === '') throw new RuntimeException('SMTP_HOST is not set');
    if ($user !== '' && $pass === '') {
        throw new RuntimeException(smtp_pass_source() === 'unreadable'
            ? 'The saved email password can\'t be read any more. Paste it again under Email account on the Notifications page.'
            : 'No email password yet, so the email account can\'t be signed in to. Paste the app password under Email account on the Notifications page.');
    }

    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $fp = @stream_socket_client($remote, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) throw new RuntimeException("Can't reach $host:$port ($errstr)");
    stream_set_timeout($fp, 20);

    $read = function () use ($fp): array {
        $data = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $data .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') break;
        }
        return [(int) substr($data, 0, 3), $data];
    };
    // $label replaces the sent line in error messages, so logins and message text
    // never reach the logs.
    $cmd = function (string $line, array $ok, ?string $label = null) use ($fp, $read): string {
        fwrite($fp, $line . "\r\n");
        [$code, $data] = $read();
        if (!in_array($code, $ok, true)) {
            throw new RuntimeException('SMTP said ' . $code . ' to ' . ($label ?? $line) . ': ' . trim($data));
        }
        return $data;
    };

    try {
        [$code, $greet] = $read();
        if ($code !== 220) throw new RuntimeException('SMTP greeting: ' . trim($greet));
        $me = parse_url(app_url(), PHP_URL_HOST) ?: 'localhost';
        $ehlo = $cmd("EHLO $me", [250]);
        if ($secure === 'tls') {
            if (!str_contains($ehlo, 'STARTTLS')) throw new RuntimeException('Server does not offer STARTTLS');
            $cmd('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new RuntimeException('TLS handshake failed');
            }
            $cmd("EHLO $me", [250]);
        }
        if ($user !== '') {
            $cmd('AUTH LOGIN', [334]);
            $cmd(base64_encode($user), [334], 'user name');
            try {
                $cmd(base64_encode($pass), [235], 'password');
            } catch (RuntimeException $e) {
                if (str_contains($e->getMessage(), ' 535')) {
                    throw new RuntimeException('The email account refused the sign in for ' . $user . '. Check that the app password is current and belongs to this account (SMTP 535).');
                }
                throw $e;
            }
        }
        if ($login_only) {
            if ($user === '') throw new RuntimeException('SMTP_USER is not set, so there is no account to sign in to.');
            $cmd('QUIT', [221]);
            return true;
        }
        $cmd("MAIL FROM:<$from>", [250]);
        foreach ($to as $one) $cmd("RCPT TO:<$one>", [250, 251]);
        $cmd('DATA', [354]);
        $lines = [];
        foreach ($headers as $k => $v) $lines[] = "$k: $v";
        $msg = implode("\r\n", $lines) . "\r\n\r\n" . $body;
        $msg = preg_replace('/^\./m', '..', $msg); // dot stuffing
        $cmd($msg . "\r\n.", [250], 'the message');
        $cmd('QUIT', [221]);
        return true;
    } finally {
        fclose($fp);
    }
}

/* ---------- how emails look ---------- */
/* A plain, readable email in the site's black and white style, with the logo on top.
   $rows are label => value pairs shown as a table; $button is [label, url].
   $o (optional): label     a short line above the title saying what kind of email it is
                  stamp     the date and time it happened
                  preheader the line a phone shows under the subject
                  note      a small line above the footer (HTML) */
function email_html(string $title, array $paragraphs, array $rows = [], ?array $button = null, array $after = [], array $o = []): string
{
    $name = (string) setting('business_name', 'Complete Drone Imagery');
    $font = 'Helvetica,Arial,sans-serif';
    $p = fn($t) => '<p style="margin:0 0 14px;font:16px/1.55 ' . $font . ';color:#111">' . $t . '</p>';
    $pre = trim((string) ($o['preheader'] ?? ''));
    if ($pre === '') $pre = trim(html_entity_decode(strip_tags((string) ($paragraphs[0] ?? '')), ENT_QUOTES, 'UTF-8'));
    $out = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="color-scheme" content="light only"><title>' . h($title) . '</title>'
        . '<style>@media (max-width:520px){.px{padding-left:20px!important;padding-right:20px!important}'
        . '.kv td{display:block!important;width:auto!important}.kv td.k{padding-bottom:0!important}.kv td.v{border-top:0!important;padding-top:2px!important}.ttl{font-size:21px!important}}</style></head>'
        . '<body style="margin:0;padding:0;background:#ececec">'
        . '<div style="display:none;max-height:0;overflow:hidden;mso-hide:all;font-size:1px;line-height:1px;color:#ececec">' . h(mb_substr($pre, 0, 140)) . str_repeat('&#8199;&#847; ', 40) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#ececec"><tr><td align="center" style="padding:24px 10px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:16px;overflow:hidden">'
        . '<tr><td class="px" style="background:#000000;padding:22px 28px" align="left">'
        . '<a href="' . h(site_url('')) . '" style="text-decoration:none"><img src="' . h(app_url('admin/img/email-logo.png')) . '" width="132" height="88" alt="' . h($name) . '" style="display:block;border:0;width:132px;height:auto;color:#ffffff;font:700 16px ' . $font . '"></a>'
        . '</td></tr>'
        . '<tr><td class="px" style="padding:28px 28px 8px">';
    if (!empty($o['label']) || !empty($o['stamp'])) {
        $out .= '<p style="margin:0 0 10px;font:600 13px/1.4 ' . $font . ';color:#555">'
            . (!empty($o['label']) ? '<span style="display:inline-block;padding:4px 10px;border:1px solid #000;border-radius:999px;color:#000">' . h($o['label']) . '</span>' : '')
            . (!empty($o['stamp']) ? '<span style="display:inline-block;padding:4px 0 4px ' . (!empty($o['label']) ? '10px' : '0') . '">' . h($o['stamp']) . '</span>' : '')
            . '</p>';
    }
    $out .= '<h1 class="ttl" style="margin:0 0 16px;font:700 24px/1.25 ' . $font . ';color:#000">' . h($title) . '</h1>';
    foreach ($paragraphs as $t) $out .= $p($t);
    if ($rows) {
        $out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:6px 0 20px;background:#f4f4f4;border-radius:12px">';
        $i = 0;
        foreach ($rows as $label => $value) {
            $line = $i++ ? 'border-top:1px solid #e3e3e3;' : '';
            $out .= '<tr class="kv"><td class="k" style="' . $line . 'padding:11px 14px;font:14px/1.45 ' . $font . ';color:#555;vertical-align:top;width:36%">' . h($label) . '</td>'
                . '<td class="v" style="' . $line . 'padding:11px 14px;font:600 14px/1.45 ' . $font . ';color:#000">' . nl2br(h($value)) . '</td></tr>';
        }
        $out .= '</table>';
    }
    if ($button) {
        $out .= '<p style="margin:6px 0 24px"><a href="' . h($button[1]) . '" style="display:inline-block;background:#000;color:#fff;text-decoration:none;padding:14px 26px;border-radius:999px;font:700 15px ' . $font . '">' . h($button[0]) . '</a></p>';
    }
    foreach ($after as $t) $out .= $p($t);
    $out .= '</td></tr>';
    if (!empty($o['note'])) {
        $out .= '<tr><td class="px" style="padding:4px 28px 0"><p style="margin:0;padding:14px 0 0;border-top:1px solid #e3e3e3;font:13px/1.5 ' . $font . ';color:#666">' . $o['note'] . '</p></td></tr>';
    }
    $contact = array_filter([h(setting('email')), h(setting('phone'))]);
    $out .= '<tr><td class="px" style="padding:18px 28px 26px;font:13px/1.6 ' . $font . ';color:#666">'
        . '<strong style="color:#000">' . h($name) . '</strong><br>' . implode(' &nbsp;|&nbsp; ', $contact)
        . '<br><a href="' . h(site_url('')) . '" style="color:#666">' . h(preg_replace('#^https?://|/$#', '', site_url(''))) . '</a></td></tr>'
        . '</table></td></tr></table></body></html>';
    return $out;
}

function email_text(string $title, array $paragraphs, array $rows = [], ?array $button = null, array $after = [], array $o = []): string
{
    // links keep their address: "Notification settings (https://...)"
    $strip = fn($t) => html_entity_decode(strip_tags(preg_replace(['#<a\s[^>]*href="([^"]+)"[^>]*>(.*?)</a>#si', '#<br\s*/?>\n?#i'], ['$2 ($1)', "\n"], (string) $t)), ENT_QUOTES, 'UTF-8');
    $out = '';
    $top = trim(($o['label'] ?? '') . (!empty($o['label']) && !empty($o['stamp']) ? ', ' : '') . ($o['stamp'] ?? ''));
    if ($top !== '') $out .= $top . "\n";
    $out .= $title . "\n\n";
    foreach ($paragraphs as $t) $out .= $strip($t) . "\n\n";
    foreach ($rows as $label => $value) $out .= $label . ': ' . str_replace("\n", "\n  ", (string) $value) . "\n";
    if ($rows) $out .= "\n";
    if ($button) $out .= $button[0] . ': ' . $button[1] . "\n\n";
    foreach ($after as $t) $out .= $strip($t) . "\n\n";
    if (!empty($o['note'])) $out .= $strip($o['note']) . "\n\n";
    return $out . setting('business_name') . "\n" . setting('email') . '  ' . setting('phone') . "\n" . site_url('') . "\n";
}
