<?php
/* Work that has to happen by the clock: booking reminders 24 hours and 1 hour before a
   shoot or the first meeting for a website, late invoices and transfers, unfinished payments, the automations that are due
   (automations.php), and sending failed emails again. api/cron.php runs
   it every few minutes; the dashboard and the website's own visitors run it too, so a late
   scheduler only delays a reminder, never loses it.

   Everything here is safe to run at any time and twice at once: each reminder has a key
   with the booking and its start time, so it goes out once, and again only when the
   shoot is moved. A cancelled booking gets none. */
defined('CDI') || exit;

const REMINDERS = [24 => '24 hours', 1 => '1 hour'];

/* An order without a date hasn't started: far away, until it gets one. */
function booking_starts(array $b): DateTimeImmutable
{
    if (!has_day($b)) return new DateTimeImmutable('2099-12-31 09:00:00', business_tz());
    return new DateTimeImmutable($b['day'] . ' ' . $b['start_time'] . ':00', business_tz());
}

/* The reminders due right now, as [booking, hours]. */
function reminders_due(DateTimeImmutable $now): array
{
    $list = rows("SELECT * FROM bookings WHERE status IN ('pending', 'confirmed') AND hold_until IS NULL AND day >= ? AND day <= ? ORDER BY day, start_time",
        [$now->modify('-1 day')->format('Y-m-d'), $now->modify('+2 days')->format('Y-m-d')]);
    $due = [];
    foreach ($list as $b) {
        $start = booking_starts($b)->getTimestamp();
        $left = $start - $now->getTimestamp();
        if ($left <= 0) continue;
        // a few minutes early, so a run every 5 to 10 minutes lands close to the time
        if ($left <= 3600 + 300) { $due[] = [$b, 1]; continue; }
        // booked less than a day ahead: the order's own email is the notice
        $booked = strtotime($b['created_at'] . ' UTC');
        if ($left <= 24 * 3600 + 300 && $booked < $start - 24 * 3600) $due[] = [$b, 24];
    }
    return $due;
}

function send_reminders(DateTimeImmutable $now): int
{
    $sent = 0;
    foreach (reminders_due($now) as [$b, $hours]) {
        $key = 'reminder:' . $hours . ':' . (int) $b['id'] . ':' . $b['day'] . 'T' . $b['start_time'];
        // done when it's on the dashboard and its email was tried (or is switched off)
        if (row('SELECT id FROM alerts WHERE dedupe_key = ?', [$key]) && (!notify_enabled('booking_reminder') || mail_log_by_key('alert:' . $key))) continue;
        // read it again: it may have been cancelled or moved a moment ago
        $fresh = booking_by_id((int) $b['id']);
        if (!$fresh || !in_array($fresh['status'], ['pending', 'confirmed'], true) || $fresh['day'] !== $b['day'] || $fresh['start_time'] !== $b['start_time']) continue;
        $when = nice_time($b['start_time']) . ' on ' . nice_date($b['day']);
        $block = delivery_block($fresh);
        [, $signed, $signed_say] = agreement_state($fresh);
        notify_booking_alert('booking_reminder', $key, $fresh,
            'Reminder, ' . ($hours === 1 ? 'in 1 hour' : 'tomorrow') . ': ' . $b['service_name'] . ' at ' . nice_time($b['start_time']) . ' (' . $b['ref'] . ')',
            kind_word($b, 'Shoot', 'First meeting') . ' in ' . REMINDERS[$hours] . ': ' . $b['name'],
            ['Your ' . h($b['service_name']) . ' ' . kind_word($b, 'shoot for ', 'meeting with ') . h($b['name']) . ' starts at ' . h($when) . ' Eastern Time.' . ($fresh['status'] === 'pending' ? ' This booking isn\'t confirmed yet.' : '')],
            ['Starts' => $when, 'Payment' => pay_state($fresh) . ($block ? '. ' . $block : ''), 'Agreement' => $signed . ($signed_say !== '' ? '. ' . $signed_say : '')]);
        log_event((int) $b['id'], 'reminder', 'Reminder ' . REMINDERS[$hours] . ' before the ' . event_word($b) . '.');
        $sent++;
    }
    return $sent;
}

/* Tries failed emails again: after 10 minutes, then 20, 40 and 80, for two days, unless
   what they say is no longer true (mail_outdated). */
function retry_failed_emails(DateTimeImmutable $now): int
{
    if (!mail_status()['ready']) return 0;
    $sent = 0;
    $list = rows("SELECT id, type, dedupe_key, booking_id, files, attempts, updated_at FROM email_log WHERE status = 'failed' AND attempts < 5 AND created_at >= ? ORDER BY id LIMIT 20",
        [gmdate('Y-m-d H:i:s', $now->getTimestamp() - 48 * 3600)]);
    foreach ($list as $r) {
        if (strtotime($r['updated_at'] . ' UTC') > $now->getTimestamp() - 600 * 2 ** ((int) $r['attempts'] - 1)) continue;
        $why = mail_outdated($r, $now);
        if ($why !== '') {
            q('UPDATE email_log SET attempts = 5, error = ? WHERE id = ?', [$why, (int) $r['id']]);
            q("UPDATE automation_runs SET status = 'skipped', detail = ?, error = NULL, updated_at = ? WHERE email_id = ? AND status = 'failed'", [$why, now_utc(), (int) $r['id']]);
            continue;
        }
        if (mail_retry((int) $r['id'])) $sent++;
        if ($sent >= 5) break;
    }
    return $sent;
}

/* Runs everything that is due, at most once a minute however often it's called. */
function run_due_jobs(bool $force = false): array
{
    $now = now_local();
    $claimed = $force || with_lock('jobs', function () use ($now) {
        if ((int) setting_now('jobs_at', '0') > $now->getTimestamp() - 60) return false;
        save_setting('jobs_at', (string) $now->getTimestamp());
        return true;
    });
    if (!$claimed) return ['ran' => false];
    $done = ['ran' => true];
    foreach (['reminders' => fn() => send_reminders($now), 'overdue' => fn() => sync_overdue(), 'holds' => fn() => release_stale_holds(),
        'orders' => fn() => crm_sweep(), 'automations' => fn() => process_due_runs(), 'emails' => fn() => retry_failed_emails($now), 'drafts' => fn() => agreement_drafts_clean()] as $job => $fn) {
        try { $done[$job] = $fn(); }
        catch (Throwable $e) { error_log('Scheduled work (' . $job . ') failed: ' . $e->getMessage()); }
    }
    return $done;
}

/* The same, after the visitor's page was sent, so nobody waits for an email server. */
function run_due_jobs_later(): void
{
    static $set = false;
    if ($set || (int) setting('jobs_at', '0') > time() - 300) return; // the scheduler is running
    $set = true;
    register_shutdown_function(function () {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        try { run_due_jobs(); } catch (Throwable $e) { error_log('Scheduled work failed: ' . $e->getMessage()); }
    });
}
