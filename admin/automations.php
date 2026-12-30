<?php
/* Automations: every workflow with its switch, when things go out, the log of what ran
   (with failed ones to try again) and the words of every email customers get. */
require __DIR__ . '/../app/admin.php';
$me = require_admin();
$who = admin_who($me);

/* An email as a customer would see it, with example details in the {words}. */
function template_example(array $t): array
{
    $vars = [];
    foreach (TEMPLATE_WORDS as $word => [, $example]) if ($example !== '') $vars[$word] = $example;
    if (!str_ends_with($t['key'], 'booking_confirmation')) $vars['payment'] = '';
    if (str_starts_with($t['key'], 'web_')) $vars['plan'] = 'We\'ll plan your first meeting with you.';
    $vars['note'] = 'The note you type on the order goes here.';
    $w = $t['words'];
    $rows = [];
    if ($t['key'] === 'inquiry_confirmation') $rows = ['Service' => $vars['service'], 'Your message' => 'What they wrote to you.'];
    elseif (in_array('invoice', $w, true)) $rows = ['Invoice' => $vars['invoice'], 'Due' => $vars['due_date'], 'Amount due' => $vars['balance']];
    elseif (str_starts_with($t['key'], 'web_')) $rows = $t['key'] === 'web_delivery' ? ['Booking' => $vars['booking'], 'Service' => 'Web development, Stand Out website', 'Your website' => 'https://www.example.com']
        : ['Booking' => $vars['booking'], 'Service' => 'Web development, Stand Out website', 'First meeting' => in_array('plan', $w, true) || in_array($t['key'], ['web_order_confirmation', 'web_agreement_request'], true) ? $vars['plan'] : $vars['date'] . ' at ' . $vars['time'] . ' Eastern Time', 'How we meet' => $vars['meeting'], 'Business address' => $vars['address']];
    elseif (str_starts_with($t['key'], 'open_')) $rows = ['Booking' => $vars['booking'], 'Service' => 'Construction progress', 'Dates' => $vars['plan'], 'Address' => $vars['address']];
    elseif ($t['key'] !== 'completed') $rows = ['Booking' => $vars['booking'], 'Service' => $vars['service'], 'Date' => $vars['date'], 'Time' => $vars['time'] . ' Eastern Time', 'Address' => $vars['address']];
    $words = ['agreement_request' => 'Read and sign', 'payment_failed' => 'Pay securely', 'delivery' => 'Download your media', 'web_agreement_request' => 'Read and sign', 'open_agreement_request' => 'Read and sign', 'web_final_payment' => 'View and pay invoice', 'web_delivery' => 'Open your website'][$t['key']]
        ?? (str_starts_with($t['key'], 'invoice_') ? 'View and pay invoice' : (in_array($t['key'], ['inquiry_confirmation', 'status_cancelled', 'completed', 'payment_confirmation', 'preshoot'], true) ? '' : 'View your booking'));
    [$subject, $title, $before, $after] = fill_template($t, $vars);
    return [$subject, $title, $before, $rows, $words !== '' ? [$words, site_url('')] : null, $after];
}

/* What was typed in the form, checked. */
function template_sent(string $key): array
{
    $t = email_template($key);
    $t['subject'] = clean_line($_POST['subject'] ?? '', 200);
    $t['title'] = clean_line($_POST['title'] ?? '', 200);
    $t['body'] = trim(str_replace("\r\n", "\n", clean($_POST['body'] ?? '', 6000)));
    return $t;
}

// the preview in the frame beside the form: what is saved, or what is typed right now
if (isset($_GET['preview'])) {
    $key = (string) $_GET['preview'];
    if (!isset(EMAIL_TEMPLATES[$key])) { http_response_code(404); exit; }
    header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: default-src 'none'; img-src 'self' https: data:; style-src 'unsafe-inline'; frame-ancestors 'self'; form-action 'none'; base-uri 'none'");
    [, $title, $before, $rows, $button, $after] = template_example(is_post() ? template_sent($key) : email_template($key));
    echo email_html($title, $before, $rows, $button, $after);
    exit;
}

$view = (string) ($_GET['view'] ?? '');
if (!in_array($view, ['log', 'emails', 'timing'], true)) $view = '';

if (is_post()) {
    $back = 'automations.php' . ($view !== '' ? '?view=' . $view : '');
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'switch') {
            $key = (string) ($_POST['key'] ?? '');
            if (!isset(AUTOMATIONS[$key]) || !empty(AUTOMATIONS[$key]['locked'])) throw new InvalidArgumentException('That automation is always on.');
            $on = !empty($_POST['on']);
            save_setting(auto_switch($key), $on ? '1' : '0');
            if ($on && $key === 'agreement_sign') agreements_release();
            notify_admin_change('admin_account', 'Automation switched ' . ($on ? 'on' : 'off') . ': ' . AUTOMATIONS[$key]['name'], 'An automation was switched ' . ($on ? 'on' : 'off'), $who, [AUTOMATIONS[$key]['name'] . ': ' . ($on ? 'on' : 'off')], 'automations.php');
            flash(AUTOMATIONS[$key]['name'] . ' is ' . ($on ? 'on.' : 'off. Nothing goes out until you switch it on again.'));
            $back = 'automations.php#a-' . $key;
        } elseif ($action === 'timing') {
            $names = ['remind_before' => 'Remind before the due date (days)', 'remind_after' => 'Remind after the due date (days)', 'preshoot_days' => 'Pre shoot instructions (days before)'];
            $before = [];
            foreach ($names as $k => $label) $before[$k] = setting($k, CRM_DEFAULTS[$k]);
            save_setting('remind_before', implode(', ', day_list((string) ($_POST['remind_before'] ?? ''))));
            $after = day_list((string) ($_POST['remind_after'] ?? ''));
            sort($after);
            save_setting('remind_after', implode(', ', $after));
            save_setting('preshoot_days', (string) max(0, min(60, (int) ($_POST['preshoot_days'] ?? 0))));
            save_setting('crm_full', '0'); // every open order is planned again within minutes
            $now = [];
            foreach ($names as $k => $label) $now[$k] = setting_now($k);
            if ($what = change_lines($before, $now, $names)) notify_admin_change('admin_account', 'Automation timing changed', 'When automations run changed', $who, $what, 'automations.php?view=timing');
            flash('Saved. Reminders that are already planned move to the new days within a few minutes.');
        } elseif ($action === 'retry') {
            $id = (int) ($_POST['id'] ?? 0);
            $r = row('SELECT * FROM automation_runs WHERE id = ?', [$id]);
            if (!$r || !run_can_retry($r)) throw new InvalidArgumentException('That one can\'t be tried again here.');
            $now = run_retry($id);
            $r = row('SELECT * FROM automation_runs WHERE id = ?', [$id]);
            flash($now === 'successful' ? 'It worked this time.' : ($now === 'skipped' ? 'Skipped: ' . lcfirst((string) $r['detail']) : ($now === 'pending' ? 'It will be tried again in a few minutes.' : 'It failed again: ' . ($r['error'] ?: 'no reason was given.'))), $now === 'failed' ? 'error' : 'ok');
            $back .= (string) ($_POST['back'] ?? '') !== '' && preg_match('/^[a-z0-9_=&%.+-]*$/i', (string) $_POST['back']) ? '&' . $_POST['back'] : '';
        } elseif ($action === 'template' || $action === 'original' || $action === 'test') {
            $key = (string) ($_POST['key'] ?? '');
            if (!isset(EMAIL_TEMPLATES[$key])) throw new InvalidArgumentException('That email doesn\'t exist.');
            $back .= '&t=' . $key;
            $name = EMAIL_TEMPLATES[$key][0];
            if ($action === 'original') {
                q('DELETE FROM email_templates WHERE k = ?', [$key]);
                notify_admin_change('admin_account', 'Email text put back: ' . $name, 'An email\'s original text was put back', $who, ['Email: ' . $name], $back);
                flash('The original text is back.');
            } else {
                $t = template_sent($key);
                $lines = $action === 'template' ? 'Saved. Customers get the new text from now on.' : '';
                if ($t['subject'] === '' || $t['body'] === '' || $t['title'] === '') throw new InvalidArgumentException('Fill in the subject, the heading and the text.');
                $unknown = template_unknown_words($t, $t['subject'] . ' ' . $t['title'] . ' ' . $t['body']);
                if ($unknown) throw new InvalidArgumentException('This email can\'t fill in ' . implode(', ', array_map(fn($w) => '{' . $w . '}', $unknown)) . '. Use the words listed under the form.');
                if ($bad = link_problem($t['body'])) throw new InvalidArgumentException($bad);
                if ($action === 'test') {
                    $to = notify_recipients();
                    if (!$to) throw new InvalidArgumentException('Add an address for alerts on the Notifications page first.');
                    [$subject, $title, $before, $rows, $button, $after] = template_example($t);
                    $ok = send_mail(implode(', ', $to), 'Test: ' . $subject, email_text($title, $before, $rows, $button, $after), email_html($title, $before, $rows, $button, $after), null, [], ['kind' => 'test', 'type' => 'test']);
                    flash($ok ? 'A test with example details went to ' . implode(', ', $to) . '. Your changes aren\'t saved yet.' : 'The test didn\'t send. See Notifications, Emails.', $ok ? 'info' : 'error');
                    $_SESSION['template_draft'] = [$key, $t['subject'], $t['title'], $t['body']];
                } else {
                    q('DELETE FROM email_templates WHERE k = ?', [$key]);
                    [, , $subject, $title, $body] = EMAIL_TEMPLATES[$key];
                    if ([$t['subject'], $t['title'], $t['body']] !== [$subject, $title, $body]) {
                        q('INSERT INTO email_templates (k, subject, title, body, updated_at) VALUES (?, ?, ?, ?, ?)', [$key, $t['subject'], $t['title'], $t['body'], now_utc()]);
                    }
                    notify_admin_change('admin_account', 'Email text changed: ' . $name, 'The text of an email was changed', $who, ['Email: ' . $name, 'Subject: ' . $t['subject']], $back);
                    flash($lines);
                }
            }
        }
    } catch (InvalidArgumentException $e) {
        // what was typed isn't lost
        if (in_array($_POST['action'] ?? '', ['template', 'test'], true) && isset(EMAIL_TEMPLATES[$_POST['key'] ?? ''])) {
            $t = template_sent((string) $_POST['key']);
            $_SESSION['template_draft'] = [$t['key'], $t['subject'], $t['title'], $t['body']];
        }
        flash($e->getMessage(), 'error');
    } catch (Throwable $e) {
        error_log('Automations page: ' . $e->getMessage());
        flash('That didn\'t work: ' . $e->getMessage(), 'error');
    }
    redirect($back);
}

$failed_n = (int) row("SELECT COUNT(*) AS n FROM automation_runs WHERE status = 'failed' AND updated_at >= ?", [gmdate('Y-m-d H:i:s', time() - 14 * 86400)])['n'];
admin_head('Automations', 'automations');
?>
<div class="page-head">
  <h1>Automations</h1>
  <p class="muted">What happens by itself when a message, an order, a payment or a date comes.</p>
</div>
<?= filter_tabs('automations.php', 'view', $view, ['' => 'Workflows', 'log' => 'Activity' . ($failed_n ? ' (' . $failed_n . ' failed)' : ''), 'emails' => 'Email templates', 'timing' => 'Timing']) ?>
<?php

/* ---------- workflows ---------- */
if ($view === ''):
    $ran = (int) setting('jobs_at', '0');
    $since = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
    $count = [];
    foreach (rows('SELECT automation, status, COUNT(*) AS n, MAX(finished_at) AS last FROM automation_runs WHERE status = \'pending\' OR created_at >= ? GROUP BY automation, status', [$since]) as $r) $count[$r['automation']][$r['status']] = $r;
    $waits = agreement_problem();
    $docs = documents();
    ?>
  <p class="gate <?= $ran > time() - 1800 ? 'is-ready' : 'is-hold' ?>"><strong><?= $ran > time() - 1800 ? 'Automations are running.' : 'Automations are waiting.' ?></strong>
    <?= $ran ? 'Reminders and planned emails were last checked ' . h(local_stamp(gmdate('Y-m-d H:i:s', $ran))) . '.' : 'Nothing was checked yet.' ?>
    <?= $ran > time() - 1800 ? '' : 'Planned emails wait until the schedule in GitHub (Actions, Booking reminders) runs, or someone opens the website.' ?></p>
  <?php foreach (AUTOMATION_GROUPS as $group => $heading): ?>
  <section class="card">
    <h2><?= h($heading) ?></h2>
    <ul class="flows">
      <?php foreach (AUTOMATIONS as $key => $a): if ($a['group'] !== $group) continue;
        $on = auto_on($key);
        $c = $count[$key] ?? [];
        $last = max(array_merge([''], array_map(fn($s) => (string) ($c[$s]['last'] ?? ''), ['successful', 'failed'])));
        $note = '';
        if ($on && in_array($key, ['agreement_sign', 'agreement_signed'], true) && $waits !== '') $note = 'Not set up yet. ' . $waits;
        if ($on && str_starts_with($key, 'sms_')) $note = sms_testing() ? 'Test copy: texts are saved, not sent.' : sms_problem();
        if ($on && $key === 'preshoot' && !array_filter($docs, fn($d) => document_has($d, 'preshoot') && document_path($d) !== '')) $note = 'No document is marked as pre shoot instructions yet, so nothing goes out.'; ?>
        <li class="flow<?= $on ? '' : ' is-off' ?>" id="a-<?= h($key) ?>">
          <div class="flow-what">
            <h3><?= h($a['name']) ?></h3>
            <p><span class="flow-when"><?= h($a['trigger']) ?>.</span> <?= h($a['what']) ?></p>
            <?php if ($note !== ''): ?><p class="flow-note"><?= h($note) ?> <a class="text-link" href="<?= $key === 'preshoot' ? 'documents.php' : (str_starts_with($key, 'sms_') ? 'notifications.php?view=email#texts' : 'settings.php#agreements') ?>"><?= $key === 'preshoot' ? 'Documents' : (str_starts_with($key, 'sms_') ? 'Text messages' : 'Settings') ?></a></p><?php endif; ?>
            <p class="flow-count"><a class="text-link" href="automations.php?view=log&amp;a=<?= h($key) ?>">Activity</a>
              <?php if (!empty($a['template'])): ?><a class="text-link" href="automations.php?view=emails&amp;t=<?= h($a['template']) ?>">Email text</a><?php endif; ?>
              <span class="muted"><?= (int) ($c['successful']['n'] ?? 0) ?> successful<?= !empty($c['failed']) ? ', <strong class="is-bad">' . (int) $c['failed']['n'] . ' failed</strong>' : '' ?><?= !empty($c['pending']) ? ', ' . (int) $c['pending']['n'] . ' planned' : '' ?> in 30 days<?= $last !== '' ? '. Last ' . h(local_stamp($last)) : '' ?></span></p>
          </div>
          <?php if (!empty($a['locked'])): ?><span class="flow-always">Always on</span>
          <?php else: ?>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="switch"><input type="hidden" name="key" value="<?= h($key) ?>"><input type="hidden" name="on" value="<?= $on ? '' : '1' ?>">
            <button class="toggle" type="submit" role="switch" aria-checked="<?= $on ? 'true' : 'false' ?>" aria-label="<?= h($a['name']) ?>"><span aria-hidden="true"><?= $on ? 'On' : 'Off' ?></span></button></form>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endforeach;

/* ---------- timing ---------- */
elseif ($view === 'timing'): ?>
  <section class="card">
    <h2>When things go out</h2>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="timing">
      <div class="grid-form">
        <?= input('remind_before', setting('remind_before', CRM_DEFAULTS['remind_before']), 'Invoice reminders before the due date', ['hint' => 'Days before, separated by commas. 7, 2 sends one a week before and one two days before. Empty sends none.', 'pattern' => '[0-9 ,]*', 'inputmode' => 'numeric']) ?>
        <?= input('remind_after', setting('remind_after', CRM_DEFAULTS['remind_after']), 'Invoice reminders after the due date', ['hint' => 'Days after. They stop as soon as the invoice is paid or cancelled.', 'pattern' => '[0-9 ,]*', 'inputmode' => 'numeric']) ?>
        <?= input('preshoot_days', setting('preshoot_days', '0'), 'Pre shoot instructions (days before the shoot)', ['type' => 'number', 'min' => '0', 'max' => '60', 'hint' => '0 sends them as soon as the booking is confirmed.']) ?>
      </div>
      <p class="hint">Reminders go out at 9 AM Eastern Time. A reminder on the due date itself and the ones 24 hours and 1 hour before a shoot have their own switches under Workflows.</p>
      <button class="btn" type="submit">Save timing</button>
    </form>
  </section>
  <?php

/* ---------- email templates ---------- */
elseif ($view === 'emails'):
    $key = (string) ($_GET['t'] ?? '');
    if (!isset(EMAIL_TEMPLATES[$key])) $key = (string) array_key_first(EMAIL_TEMPLATES);
    $t = email_template($key);
    $draft = $_SESSION['template_draft'] ?? null;
    unset($_SESSION['template_draft']);
    if ($draft && $draft[0] === $key) [, $t['subject'], $t['title'], $t['body']] = $draft;
    ?>
  <div class="mail-edit">
    <nav class="card mail-list" aria-label="Emails">
      <ul>
        <?php foreach (EMAIL_TEMPLATES as $k => $e): $changed = email_template($k)['changed']; ?>
          <li><a href="automations.php?view=emails&amp;t=<?= h($k) ?>"<?= $k === $key ? ' aria-current="page"' : '' ?>><?= h($e[0]) ?><?= $changed ? '<span class="mail-changed">Changed</span>' : '' ?></a></li>
        <?php endforeach; ?>
      </ul>
    </nav>
    <section class="card">
      <h2><?= h($t['name']) ?></h2>
      <p class="muted"><?= h($t['when']) ?></p>
      <form method="post" action="automations.php?view=emails">
        <?= csrf_field() ?><input type="hidden" name="key" value="<?= h($key) ?>">
        <?= input('subject', $t['subject'], 'Subject', ['required' => true, 'maxlength' => '200']) ?>
        <?= input('title', $t['title'], 'Heading', ['required' => true, 'maxlength' => '200']) ?>
        <?= input('body', $t['body'], 'Text', ['type' => 'textarea', 'rows' => '12', 'required' => true, 'maxlength' => '6000',
            'hint' => 'Leave an empty line to start a new paragraph. [words](https://address) makes a link.']) ?>
        <div class="form-actions">
          <button class="btn" type="submit" name="action" value="template">Save</button>
          <button class="btn btn-line" type="submit" name="action" value="preview" formaction="automations.php?preview=<?= h($key) ?>" formtarget="mail-preview">Preview</button>
          <button class="btn btn-line" type="submit" name="action" value="test">Send me a test</button>
          <?php if ($t['changed']): ?><button class="linkish" type="submit" name="action" value="original" formnovalidate data-confirm="Put the original text of this email back?">Put the original back</button><?php endif; ?>
        </div>
      </form>
      <details class="words" open>
        <summary>Words that are filled in for each customer</summary>
        <dl>
          <?php foreach ($t['words'] as $w): ?><div><dt><code>{<?= h($w) ?>}</code></dt><dd><?= h(TEMPLATE_WORDS[$w][0]) ?></dd></div><?php endforeach; ?>
        </dl>
      </details>
      <h3>Preview</h3>
      <p class="hint">With example details.</p>
      <iframe class="mail-preview" name="mail-preview" title="Preview of the email" src="automations.php?preview=<?= h($key) ?>"></iframe>
    </section>
  </div>
  <?php

/* ---------- activity ---------- */
else:
    $status = (string) ($_GET['status'] ?? '');
    $only = (string) ($_GET['a'] ?? '');
    $search = clean($_GET['q'] ?? '', 100);
    $page = max(1, (int) ($_GET['p'] ?? 1));
    $where = ['1 = 1'];
    $args = [];
    if (isset(RUN_STATUSES[$status])) { $where[] = 'r.status = ?'; $args[] = $status; } else $status = '';
    if (isset(AUTOMATIONS[$only])) { $where[] = 'r.automation = ?'; $args[] = $only; } else $only = '';
    if ($search !== '') {
        $where[] = '(LOWER(b.ref) LIKE ? OR LOWER(b.name) LIKE ? OR LOWER(c.name) LIKE ? OR LOWER(c.email) LIKE ? OR LOWER(v.number) LIKE ?)';
        array_push($args, ...array_fill(0, 5, '%' . mb_strtolower($search) . '%'));
    }
    $size = 60;
    $list = rows('SELECT r.*, b.ref, b.name AS booking_name, c.name AS contact_name, c.email AS contact_email, v.number, e.status AS mail_status, e.recipient, e.kind AS mail_kind
        FROM automation_runs r LEFT JOIN bookings b ON b.id = r.booking_id LEFT JOIN contacts c ON c.id = r.contact_id LEFT JOIN invoices v ON v.id = r.invoice_id LEFT JOIN email_log e ON e.id = r.email_id
        WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . ($status === 'pending' ? 'r.due_at, r.id' : "COALESCE(r.finished_at, r.created_at) DESC, r.id DESC") . ' LIMIT ' . ($size + 1) . ' OFFSET ' . ($size * ($page - 1)), $args);
    $more = count($list) > $size;
    $list = array_slice($list, 0, $size);
    $keep = array_filter(['status' => $status, 'a' => $only, 'q' => $search], fn($v) => $v !== '');
    $names = ['' => 'Every automation'];
    foreach (AUTOMATIONS as $k => $a) $names[$k] = $a['name'];
    ?>
  <form class="search card" method="get" role="search">
    <input type="hidden" name="view" value="log">
    <?= input('q', $search, 'Search', ['type' => 'search', 'placeholder' => 'Order or invoice number, customer or email']) ?>
    <?= select('a', $only, 'Automation', $names) ?>
    <?= select('status', $status, 'Status', ['' => 'Any status'] + RUN_STATUSES) ?>
    <div class="filter-actions"><button class="btn" type="submit">Show</button><?php if ($keep): ?><a class="text-link" href="automations.php?view=log">Clear</a><?php endif; ?></div>
  </form>
  <section class="card">
    <?php if (!$list): ?><p class="muted"><?= $keep ? 'Nothing matches.' : 'Nothing ran yet. Everything that runs, or is planned, shows up here.' ?></p><?php else: ?>
    <?= runs_table($list, true, http_build_query($keep + ($page > 1 ? ['p' => $page] : []))) ?>
    <?php if ($more || $page > 1): ?><p class="pages"><?php if ($page > 1): ?><a class="btn btn-line" href="automations.php?<?= h(http_build_query(['view' => 'log', 'p' => $page - 1] + $keep)) ?>">Newer</a><?php endif; ?>
      <?php if ($more): ?><a class="btn btn-line" href="automations.php?<?= h(http_build_query(['view' => 'log', 'p' => $page + 1] + $keep)) ?>">Older</a><?php endif; ?></p><?php endif; ?>
    <?php endif; ?>
  </section>
<?php endif;
admin_foot();
