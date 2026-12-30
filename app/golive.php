<?php
/* What has to be ready before customers pay with real money, checked by itself
   (admin/golive.php), and the connection to Stripe's updates (webhook) with one press. */
defined('CDI') || exit;

/* ---------- Stripe's updates ----------
   Stripe calls api/stripe-webhook.php when a payment goes through, fails or is refunded.
   Each call is signed with a secret that Stripe gives once, when the address is added.
   STRIPE_WEBHOOK_SECRET in the hosting environment works, and so does the button on the
   Go live page: it adds the address in Stripe and keeps the secret locked (secret_lock). */
function stripe_hook_saved(): array
{
    $h = json_decode(setting_now('stripe_hook'), true);
    return is_array($h) && ($h['mode'] ?? '') === stripe_mode() ? $h : [];
}

function stripe_mode(): string { return stripe_test_mode() ? 'test' : 'live'; }

/* The secrets a call may be signed with. */
function stripe_hook_secrets(): array
{
    $saved = stripe_hook_saved();
    return array_values(array_filter([(string) cfg('STRIPE_WEBHOOK_SECRET', ''), $saved ? (string) secret_unlock((string) $saved['secret']) : '']));
}

/* This system's address as Stripe has it: [endpoint or null, "" or what is wrong]. */
function stripe_hook_state(): array
{
    $url = app_url('api/stripe-webhook.php');
    $found = null;
    $saved = stripe_hook_saved();
    foreach (stripe('GET', 'webhook_endpoints', ['limit' => 100])['data'] ?? [] as $e) {
        if (($e['url'] ?? '') !== $url) continue;
        if (!$found || $e['id'] === ($saved['id'] ?? '')) $found = $e;
    }
    if (!$found) return [null, 'Stripe doesn\'t know this system\'s address yet.'];
    if (($found['status'] ?? '') !== 'enabled') return [$found, 'The address is switched off in Stripe.'];
    if (!stripe_hook_secrets()) return [$found, 'The address is in Stripe, but its signing secret isn\'t here.'];
    if (($found['enabled_events'] ?? []) !== ['*'] && array_diff(STRIPE_EVENTS, $found['enabled_events'] ?? [])) return [$found, 'Stripe doesn\'t send every update this system needs.'];
    return [$found, ''];
}

/* Adds the address in Stripe, or repairs it. */
function stripe_hook_connect(): void
{
    if (!stripe_on()) throw new InvalidArgumentException('Add the Stripe keys first.');
    $url = app_url('api/stripe-webhook.php');
    if (!str_starts_with($url, 'https://')) throw new InvalidArgumentException('Stripe can only reach an https address. This works on the real site.');
    [$at, $wrong] = stripe_hook_state();
    if ($wrong === '') return;
    $saved = stripe_hook_saved();
    $set = ['url' => $url, 'enabled_events' => STRIPE_EVENTS];
    if ($at && ($at['id'] === ($saved['id'] ?? '') || (string) cfg('STRIPE_WEBHOOK_SECRET', '') !== '')) {
        stripe('POST', 'webhook_endpoints/' . rawurlencode($at['id']), $set + ['disabled' => 'false']);
        return;
    }
    $new = stripe('POST', 'webhook_endpoints', $set + ['api_version' => STRIPE_VERSION, 'description' => 'Bookings: payments, refunds and disputes']);
    if (empty($new['secret'])) throw new RuntimeException('Stripe added the address without a signing secret.');
    save_setting('stripe_hook', json_encode(['id' => $new['id'], 'mode' => stripe_mode(), 'secret' => secret_lock($new['secret'])]));
}

/* ---------- the list ----------
   Each line: [group, title, state, what it means, link or null]. States: done, todo (has to
   be ready before real payments) and look (works without it, but have a look). */
function golive_checks(array $me): array
{
    $c = [];
    $add = function (string $group, string $title, string $state, string $text, ?array $link = null) use (&$c) { $c[] = [$group, $title, $state, $text, $link]; };
    $host = fn(string $url) => strtolower((string) parse_url($url, PHP_URL_HOST));
    $keys = 'Vercel, the dashboard\'s project, Settings, Environment Variables';

    // addresses
    $g = 'Addresses and security';
    $https = str_starts_with(site_url(''), 'https://') && str_starts_with(app_url(''), 'https://');
    $add($g, 'Secure connection (SSL)', $https ? 'done' : 'todo', $https ? 'The website and this dashboard both open with https.' : 'The addresses in SITE_URL and APP_URL have to start with https.');
    $own = !preg_match('/(^|\.)vercel\.app$|^localhost$|^127\./', $host(site_url('')));
    $add($g, 'The website\'s own address', $own ? 'done' : 'todo', $own ? 'Customers see ' . $host(site_url('')) . '.' : 'It still runs at ' . $host(site_url('')) . '. Once completedroneimagery.com points to the new site, set SITE_URL to https://completedroneimagery.com (' . $keys . ').');
    $open = array_filter(rows('SELECT email, totp FROM admins ORDER BY id'), fn($a) => !twostep_on($a));
    $add($g, 'Two step login', $open ? 'todo' : 'done', $open ? 'Off for ' . implode(', ', array_column($open, 'email')) . '. Each login turns it on for itself.' : 'Every login needs the password and a code from the phone.', $open ? ['Turn it on', 'settings.php#twostep'] : null);
    if ((string) cfg('ADMIN_SETUP_KEY', '') !== '' || (string) cfg('ADMIN_SETUP_HASH', '') !== '') $add($g, 'Setup code', 'look', 'It has done its job. Remove ADMIN_SETUP_KEY (' . $keys . ').');

    if ((string) cfg('ADMIN_RESET_KEY', '') !== '') $add($g, 'Password key', 'look', 'ADMIN_RESET_KEY is only for a lost password. Remove it when you\'re done (' . $keys . ').');

    // Stripe
    $g = 'Card and bank payments (Stripe)';
    if (!stripe_on()) {
        $add($g, 'Stripe\'s keys', 'todo', 'Add STRIPE_SECRET_KEY and STRIPE_PUBLISHABLE_KEY (' . $keys . '), then deploy again.');
    } else {
        $test = stripe_test_mode();
        $pk = stripe_publishable_key();
        $same = $pk !== '' && str_starts_with($pk, 'pk_test_') === $test;
        $add($g, 'Stripe\'s keys', !$test && $same ? 'done' : 'todo', !$same ? 'The two keys don\'t belong together: one is for tests and one is live, or the publishable key is missing.'
            : ($test ? 'Test mode: no real money moves. For real payments put the two live keys in their place (' . $keys . ').' : 'Live keys: payments are real.'));
        try {
            $a = stripe('GET', 'account');
            $ok = !empty($a['charges_enabled']) && ($a['payouts_enabled'] ?? true);
            $add($g, 'Stripe account', $ok ? 'done' : 'todo', $ok ? 'It can take payments and pay them out to your bank.' : 'Stripe still needs something from you before it takes payments or pays them out. Open your Stripe dashboard.');
            [, $wrong] = stripe_hook_state();
            $add($g, 'Stripe\'s updates', $wrong === '' ? 'done' : 'todo', $wrong === '' ? 'Stripe tells this system about every payment, refund and dispute.' : $wrong . ' Press Connect and it\'s set up for you.', $wrong === '' ? null : ['Connect', 'hook']);
            if (setting_on('allow_ach')) {
                $ach = ($a['capabilities']['us_bank_account_ach_payments'] ?? '') === 'active';
                $add($g, 'Pay by bank (ACH)', $ach ? 'done' : 'todo', $ach ? 'Your Stripe account can take bank payments.' : 'The website offers it, but your Stripe account can\'t take it yet. Switch ACH Direct Debit on in Stripe, Settings, Payment methods, or untick it here.', $ach ? null : ['Ways to pay', 'settings.php#payments']);
            }
            if (setting_on('allow_wallets')) {
                $reg = setting_now('wallet_domain') === $host(site_url('')) . '|' . stripe_mode();
                $add($g, 'Apple Pay and Google Pay', $reg ? 'done' : 'todo', $reg ? $host(site_url('')) . ' is registered with Stripe.' : 'Apple Pay only shows on an address that is registered with Stripe. Press the button in Settings, Connections, once the website has its own address.', $reg ? null : ['Register it', 'settings.php#connections']);
            }
            if (tax_on()) {
                $t = (string) (stripe('GET', 'tax/settings')['status'] ?? '');
                $regs = count(stripe('GET', 'tax/registrations', ['status' => 'active', 'limit' => 1])['data'] ?? []);
                $add($g, 'Sales tax', $t === 'active' && $regs ? 'done' : 'look', $t !== 'active' ? 'Stripe Tax isn\'t finished in your Stripe account, so no tax is added.' : ($regs ? 'Stripe Tax adds it where you are registered.' : 'No tax is added until you register a state in Stripe, Tax. Ask your accountant whether you have to.'));
            }
        } catch (Throwable $e) {
            $add($g, 'Stripe\'s answer', 'todo', 'Stripe didn\'t answer the checks: ' . $e->getMessage());
        }
    }
    if (setting_on('allow_paypal')) $add('PayPal', 'PayPal', paypal_on() ? (paypal_live() ? 'done' : 'todo') : 'look', paypal_on() ? (paypal_live() ? 'Connected.' : 'Connected for tests. Set PAYPAL_MODE to live with the live keys.') : 'Not connected, so the website doesn\'t offer it. Add the PayPal keys whenever you want it.');

    // messages
    $g = 'Emails and texts';
    $smtp = (bool) mail_status()['ready'];
    $last = row("SELECT status, error FROM email_log WHERE status IN ('sent', 'failed') ORDER BY id DESC LIMIT 1");
    $add($g, 'Emails', $smtp && ($last['status'] ?? '') === 'sent' ? 'done' : 'todo', !$smtp ? 'Emails are only saved, not sent. Set MAIL_TRANSPORT to smtp (' . $keys . '), then paste the Google app password under Notifications.'
        : (!$last ? 'Connected. Send yourself a test.' : ($last['status'] === 'sent' ? 'Working: the last email was delivered.' : 'The last email failed: ' . $last['error'])), $smtp && ($last['status'] ?? '') === 'sent' ? null : ['Open Notifications', 'notifications.php']);
    $sms = sms_ready() && !sms_testing();
    $add($g, 'Text messages', $sms ? 'done' : 'look', $sms ? 'Connected. Customers and you get a text about each payment.' : 'Not connected, so payments are only confirmed by email. It needs a Twilio account with a number registered for business texts, and TWILIO_ACCOUNT_SID, TWILIO_AUTH_TOKEN and TWILIO_FROM (' . $keys . ').', $sms ? null : ['Open Notifications', 'notifications.php?view=email#texts']);
    $ran = (int) setting('jobs_at', '0');
    $fresh = time() - $ran < 1800;
    $add($g, 'Reminders and automations', $fresh ? 'done' : 'look', $fresh ? 'They run by themselves, last ' . max(1, intdiv(time() - $ran, 60)) . ' minutes ago.' : 'They haven\'t run for a while. In GitHub, under Actions, Booking reminders has to be on.');

    // business
    $g = 'Your business';
    $sign = agreement_problem();
    $add($g, 'Your signature on agreements', $sign === '' ? 'done' : 'todo', $sign === '' ? 'Name, title and signature are set.' : $sign, $sign === '' ? null : ['Open Agreements', 'settings.php#agreements']);
    $wait = (int) row('SELECT COUNT(*) AS n FROM bookings WHERE ' . NEEDS_OWNER)['n'];
    if ($wait) $add($g, 'Orders waiting for you', 'look', $wait . ($wait === 1 ? ' order needs' : ' orders need') . ' your price, answer or a call about the payment.', ['Open them', 'orders.php?show=you']);
    return $c;
}
