<?php
/* Sends email. MAIL_TRANSPORT picks how:
     smtp  a mail server (Google Workspace, the hosting account, or a sending service)
     mail  PHP's built in mail() on the hosting account
     log   writes each email to storage/mail instead of sending it (testing)
   A failed email never stops a booking: the error goes to the booking's history and
   send_mail() returns false. */
defined('CDI') || exit;

/* $files: attachments, each [file name, MIME type, contents]. */
function send_mail(string $to, string $subject, string $text, ?string $html = null, ?string $reply_to = null, array $files = []): bool
{
    $from = (string) cfg('MAIL_FROM', setting('email', ''));
    $from_name = (string) cfg('MAIL_FROM_NAME', setting('business_name', ''));
    if (!valid_email($to) || !valid_email($from)) return false;

    $boundary = 'b_' . bin2hex(random_bytes(12));
    $domain = substr(strrchr($from, '@'), 1) ?: 'localhost';
    $headers = [
        'Date' => date(DATE_RFC2822),
        'From' => mail_address($from, $from_name),
        'To' => $to,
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

    $transport = (string) cfg('MAIL_TRANSPORT', 'log');
    try {
        if ($transport === 'smtp') return smtp_send($from, $to, $headers, $body);
        if ($transport === 'mail') {
            $extra = $headers;
            unset($extra['To'], $extra['Subject']);
            $lines = [];
            foreach ($extra as $k => $v) $lines[] = "$k: $v";
            return mail($to, $headers['Subject'], $body, implode("\r\n", $lines), '-f' . $from);
        }
        return log_mail($headers, $body);
    } catch (Throwable $e) {
        error_log('Mail to ' . $to . ' failed: ' . $e->getMessage());
        return false;
    }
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

function smtp_send(string $from, string $to, array $headers, string $body): bool
{
    $host = (string) cfg('SMTP_HOST', '');
    $port = (int) cfg('SMTP_PORT', 587);
    $secure = strtolower((string) cfg('SMTP_SECURE', 'tls'));
    $user = (string) cfg('SMTP_USER', '');
    $pass = (string) cfg('SMTP_PASS', '');
    // Google shows app passwords in groups of four; the spaces aren't part of it
    if (preg_match('/(^|\.)(gmail|google|googlemail)\.com$/i', $host)) $pass = preg_replace('/\s+/', '', $pass);
    if ($host === '') throw new RuntimeException('SMTP_HOST is not set');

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
            $cmd(base64_encode($pass), [235], 'password');
        }
        $cmd("MAIL FROM:<$from>", [250]);
        $cmd("RCPT TO:<$to>", [250, 251]);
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

/* A plain, readable email in the site's black and white style. $rows are label => value
   pairs shown as a table; $button is [label, url]. */
function email_html(string $title, array $paragraphs, array $rows = [], ?array $button = null, array $after = []): string
{
    $biz = h(setting('business_name', 'Complete Drone Imagery'));
    $p = fn($t) => '<p style="margin:0 0 14px;font:16px/1.55 Helvetica,Arial,sans-serif;color:#111">' . $t . '</p>';
    $out = '<!doctype html><html><body style="margin:0;background:#f2f2f2;padding:24px 12px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#fff;border-radius:14px">'
        . '<tr><td style="background:#000;color:#fff;padding:22px 28px;border-radius:14px 14px 0 0;font:600 15px Helvetica,Arial,sans-serif;letter-spacing:.02em">' . $biz . '</td></tr>'
        . '<tr><td style="padding:30px 28px 10px">'
        . '<h1 style="margin:0 0 18px;font:700 24px/1.25 Helvetica,Arial,sans-serif;color:#000">' . h($title) . '</h1>';
    foreach ($paragraphs as $t) $out .= $p($t);
    if ($rows) {
        $out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:6px 0 18px;background:#f5f5f5;border-radius:10px">';
        foreach ($rows as $label => $value) {
            $out .= '<tr><td style="padding:10px 14px;font:14px Helvetica,Arial,sans-serif;color:#555;vertical-align:top;width:38%">' . h($label) . '</td>'
                . '<td style="padding:10px 14px;font:600 14px/1.45 Helvetica,Arial,sans-serif;color:#000">' . nl2br(h($value)) . '</td></tr>';
        }
        $out .= '</table>';
    }
    if ($button) {
        $out .= '<p style="margin:8px 0 22px"><a href="' . h($button[1]) . '" style="display:inline-block;background:#000;color:#fff;text-decoration:none;padding:13px 24px;border-radius:999px;font:600 15px Helvetica,Arial,sans-serif">' . h($button[0]) . '</a></p>';
    }
    foreach ($after as $t) $out .= $p($t);
    $out .= '</td></tr><tr><td style="padding:18px 28px 26px;font:13px/1.5 Helvetica,Arial,sans-serif;color:#666">'
        . $biz . '<br>' . h(setting('email')) . ' &nbsp; ' . h(setting('phone')) . '</td></tr>'
        . '</table></td></tr></table></body></html>';
    return $out;
}

function email_text(string $title, array $paragraphs, array $rows = [], ?array $button = null, array $after = []): string
{
    $strip = fn($t) => html_entity_decode(strip_tags($t), ENT_QUOTES, 'UTF-8');
    $out = $title . "\n\n";
    foreach ($paragraphs as $t) $out .= $strip($t) . "\n\n";
    foreach ($rows as $label => $value) $out .= $label . ': ' . $value . "\n";
    if ($rows) $out .= "\n";
    if ($button) $out .= $button[0] . ': ' . $button[1] . "\n\n";
    foreach ($after as $t) $out .= $strip($t) . "\n\n";
    return $out . setting('business_name') . "\n" . setting('email') . '  ' . setting('phone') . "\n";
}
