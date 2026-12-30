# Complete Drone Imagery: booking system and admin dashboard

The PHP side of completedroneimagery.com: online booking, checkout (Stripe and PayPal, US dollars only), invoices (numbered, with PDFs), payments and their history, email alerts and reminders, the contact form and the admin dashboard at `/admin/`. Data is kept in a MySQL or Postgres database (SQLite for local testing).

The website's pages (HTML, CSS, JavaScript) are in the separate repo `media644/Complete-Drone-Imagery`; the pages that use this code are `order.html`, `pricing.html` and `contact.html`. **On the hosting, both repos go into the same web folder** (usually `public_html`), because the pages talk to `api/` on the same site. The website's `.htaccess` adds HTTPS, redirects and caching.

## Folders

- `app/`: the code behind everything (database and its tables, prices and open times, Stripe, emails, admin layout) and `config.example.php`. Blocked from visitors by its `.htaccess`.
- `api/`: what the pages talk to:
  - `catalog.php`: services, packages, add ons, areas and payment options
  - `slots.php`: open dates and start times for a package in a month
  - `quote.php`: the price of an order, with sales tax and the deposit, before it is placed
  - `book.php`: makes a booking and starts its payment (prices are worked out here, never taken from the browser)
  - `booking.php`: a booking's details for its confirmation screen (needs the private link)
  - `pay.php`: pay what is owed (the full amount, the deposit or the balance), try a payment again, or let go of an unpaid order
  - `invoice.php`: the customer's invoice as a PDF (from the link on their booking page and in emails)
  - `contact.php`: the contact form
  - `content.php`: website text changed in the admin, and the Resources page's documents
  - `document.php`: opens or downloads one of the public documents
  - `stripe-webhook.php` and `paypal-webhook.php`: Stripe and PayPal tell the site about payments here
  - `sign.php`: signs the agreement of an order that is already placed (from the customer's own link)
  - `agreement.php`: a customer's own signed agreement as a PDF
  - `cron.php`: runs what is due (reminders, planned emails, agreements) and tidies up; called every 5 minutes (see "Alerts and reminders")
- `admin/`: the admin dashboard.
- `storage/`: saved test emails, and the database file when SQLite is used for testing. Blocked from visitors.

It runs in two ways:

- **On Vercel**, as its own project, from the `Dockerfile` (PHP 8.4 with the FrankenPHP web server), with Vercel's Postgres (Neon) as the database. The website stays a separate Vercel project and its pages call this one at its address (the `cdi-api` tag on every page). See "Deploy on Vercel" below.
- **On ordinary PHP hosting** (PHP 8.1 or newer with MySQL, such as Hostinger or hosting.com), in the same web folder as the website. See "Hosting and setup" below.

## How booking works

Booking runs on the site itself. The website no longer links to the Aryeo customer portal.

- **Booking steps** (`order.html`): service, package (with property size and add ons where they apply), date and time, details and shoot address, agreement, payment. The customer reads and signs the Media Services Agreement before paying, see "Agreements".
- **Open times:** each package has its own first and last start time and its own calendar block (setup and drive time included), some for each property size. A block can be the entire day, which needs a day without any other booking. The open days (Monday to Saturday to start with), the notice needed (48 hours, as in the agreement) and how far ahead people can book (90 days) count for all of them. A package without its own rules uses the general ones under Hours: the opening hours and 6 hours kept free. Days off can be blocked. Two people can never book overlapping times. Times are Eastern Time.
- **Without a date:** web development and construction progress are ordered without a date and time (a tick on the service). They show under "No date yet" until the date is added on the order.
- **Prices are worked out on the server** from the database, never taken from the browser.
- **Travel fees:** each area in the admin has ZIP codes and a fee. A ZIP that matches an area selects it; otherwise the customer chooses one. An area with no fee set, or "somewhere else", books as a request: the time is held, the total shows "To be confirmed", and the company sets the price in the admin and sends the invoice.
- **Full payment:** every service is paid in full when ordering. Payment is due at booking, also on an invoice; the only way to pay later is Book now, pay later. A deposit is switched off since December 28, 2026 and can be switched on again in Settings. Customers can't choose an invoice or Net 30 any more (December 29, 2026).
- **Book now, pay later:** only for residential real estate. The customer writes their brokerage, pays nothing, and the booking is confirmed straight away with an invoice due in 30 days. The server refuses it for every other service (`PAYLATER_SERVICE` in `app/checkout.php`). The owner can switch it off in Settings.
- **Deposit (when it's on):** the customer pays in full or a deposit (the percent is in Settings). The deposit isn't refundable, and the checkout says so next to the amount and in the agreement box. The rest is collected with a secure payment link before the finished media is delivered: an order with money still owed can't be marked delivered until it's paid.
- **Payment methods (US dollars only):** card (Visa, Mastercard, American Express, Discover), Apple Pay and Google Pay, bank account (ACH Direct Debit with instant verification), bank or wire transfer (Stripe gives each customer their own account details and matches the money by itself), and PayPal. Each can be switched on or off in Settings, and one that isn't connected yet shows "Opens soon". Card and bank details are typed into Stripe's own fields and never touch this site. PayPal is connected directly, because Stripe doesn't offer PayPal to US businesses.
- **Safety:** amounts are worked out on the server, an order sent twice is only made once, each webhook message is checked for its signature and handled once, and the amount and currency received are compared with what was asked for. The time is held for 40 minutes while a card or PayPal payment is finished, and 5 business days for a transfer. ACH takes up to 4 business days, and the booking shows Processing until it arrives.
- **While no online payment is connected:** the customer places the order, its time is held, and the company takes the payment itself. The booking is confirmed once the payment is recorded in the dashboard.
- **Invoices:** each has a number that counts up each year (INV-2026-0001, the prefix is set in Settings), a due date (the day it is made, because payment is due at booking; 30 days for Book now, pay later) and a PDF in the site's black and white style.
- **Sales tax:** worked out by Stripe Tax when it is switched on in Settings. Stripe only adds tax in states where the company is registered (Stripe, Tax, Registrations), so until that is set up it adds nothing.
- **Payment status:** pending, processing, paid, deposit_paid, awaiting_transfer, overdue, failed, expired, refunded and disputed. Every payment (online, or check, cash and transfers recorded in the admin) is kept, so part payments add up and each order has a payment history. Refunds and disputes made in Stripe or PayPal show here by themselves.
- **Emails:** the customer gets a confirmation (and a receipt when paid, a payment link for the balance, and a note when the booking is rescheduled, cancelled or completed). The company gets an alert for each new order, booking and contact message, with reply going to the customer.

## Automations

`app/automations.php` holds the list of automations (`AUTOMATIONS`) and runs them; `/admin/automations.php` shows them, switches them on and off, and keeps the log.

- **Every run is a row** in `automation_runs` with the automation, what started it, the customer, order or invoice, its status (Successful, Pending, Failed, Skipped), its email and any error. A run has a key (such as `booking:12` or `7:2027-01-20:3`) that is unique for its automation, so nothing is sent twice, whatever is clicked or called again.
- **Planned runs** (shoot reminders, invoice reminders, pre shoot instructions, agreements) are rows with a time. When a booking is moved, cancelled or paid, or an invoice changes, `crm_sync()` plans them again. The clock sends what is due.
- **Failures** are kept with their reason, tried again by themselves where that is safe, and can be tried again from the log.
- **Emails** are made from templates (`app/templates.php`). The owner's changes are kept in `email_templates`; the original text stays in the code.
- **Contacts:** one per email address (`contacts`), made from messages and orders. **Order status** (`bookings.stage`) follows the booking, its payment and the delivery by itself.
- Orders from before this version (`crm_since`) get no automatic emails.

## Agreements

The Media Services Agreement is signed on the website, in the order form's Agreement step, before anything is paid. `app/agreements.php` does it.

- **The customer** sees the official pages of both documents (pictures of the PDFs in `assets/docs/pages` of the website) with the order's details written on the agreement, and draws a signature or adds a photo of one. Under it they tick "I have read and agree to the Creative Process" and "I have read and agree to the Media Services Agreement"; the button opens once both are ticked. The Payment step has the same boxes for the website policies (links to the Client resources page, where both documents are) and the payment policies (links to the agreement: sections 4 and 5), for every way to pay. The server refuses an order without them, and one with a final price without the signature. The page never keeps it anywhere else.
- **The company's** name, title and signature are set in Settings, Agreements. The signature is private: it's in the database (table `private_files`), never in the code. A customer sees it on their own agreement once their order is filled in. It's added the moment the customer signs, with the same date, or later when it was missing in Settings.
- **The finished PDF** has both signatures at their places on page 3 and a last page with the record: who signed, when, how (drawn or a photo), from which address and browser, and a fingerprint of the document. Both sides get it by email once the booking is confirmed (paid, or Book now, pay later), and it stays with the order.
- **Open the PDF** on the order page makes the same PDF before the order is sent (`api/agreement-draft.php`), with a line at the foot that says it's a preview. What it's made from is deleted after ten minutes.
- **Orders whose price is set later** are signed in the same step, with "To be confirmed" as the amount. Once you set the price, the order's page says that the amount changed since the customer signed, and "Ask for a new signature" sends them the agreement with the final price. An older order that was placed without a signature gets a link by email once its price is set.
- **When an order changes after it was signed** (price, date, address), nothing is signed over it: the order's page says what changed and can ask for a new signature.
- The details are written at fixed places on version 20 of the agreement (checked by its fingerprint); `agreement_marks()` has the places, for the page and the PDF. New versions of the two documents need new pictures and, for the agreement, new places. Another file marked Agreement on the Documents page is kept as it is, and the details and signatures go in a file of their own.
- Orders from before this (`sign_since`) are not asked by themselves.

## Alerts and reminders

- **Alerts** go to the addresses on the Notifications page (up to 5) as soon as something happens, and each one is also kept in the dashboard. The same event is never emailed twice, and a failed email can be sent again from the log.
- **Reminders** go out 24 hours and 1 hour before a shoot, in Eastern Time, once each. A booking that is moved gets new ones, and a cancelled one gets none.
- **What runs them:** `api/cron.php`, called every 5 minutes. On Vercel's Hobby plan its own cron only runs once a day, so `.github/workflows/reminders.yml` calls it from GitHub Actions instead. Normal visits to the site also run it when it's due. GitHub can run a few minutes late, and pauses schedules after 60 days with no activity in the repo (it emails first; one click turns them back on).

## Payments, step by step

- **Card:** Stripe asks the customer's bank to confirm every card payment (3D Secure, a code or the bank's app) when `card_verify` is on in Settings. The bank decides whether it shows a window; cards that don't support it go through as usual.
- **Pay on your phone:** the QR code opens Stripe's own payment page, which is made with the order and holds its time for 30 minutes.
- **After a payment** the customer and the business each get an email and a text (`app/sms.php`, sent through the company's Twilio account). Each one goes out once, is kept in Automations, Activity, and can be tried again there.
- **Book now, pay later** takes a time without a payment, so one customer can have 3 unpaid orders at a time (10 once they have paid for an order): `PAYLATER_OPEN` in `app/booking.php`.
- **Pay Later – We Will Contact You** is only for construction progress and web development (`CONTACT_SERVICES` in `app/checkout.php`), which have no date to choose either. The order is booked without a payment or an invoice, the business gets the new order email, and it waits as "Awaiting payment discussion" in Orders (Waiting for you) and Payments. After the call, make the invoice on the order (a website can ask for the first payment only) or record a payment.
- **Coupon:** the email with the signed Media Services Agreement has the code CDI10 for 10% off the next service (`{coupon}` in the template Signed agreement). Code and percent are in Settings, Payments; an empty code turns it off. Customers type it with their details on the order page. It works for anyone with an earlier confirmed order under the same email or phone, on any service, and takes its percent off the package and add ons. The discount is a line of its own on the order, in the emails and on the invoice; the agreement and the payment have the final amount.

## Security

- **Payments:** card and bank details go straight to Stripe, never through this system. A payment only counts when Stripe says so (signed webhook, or asked from the server), never because the browser says it.
- **Dashboard:** passwords are stored hashed. Each login can turn on two step login (a code from the phone, `app/twostep.php`) in Settings. Logins end after 4 hours idle or 24 hours, and a changed password ends every other one. Guessing is limited per visitor and per login.
- **Forgot password** (`admin/forgot.php`, `app/reset.php`): the email address, then a code of 6 digits by email (10 minutes, 5 tries, one use, only in the same browser, at most 10 resets a day for a login), then the new password twice. When two step login is on, the authenticator app's code is asked for too. It never says whether an address has a login, ends every open login, and tells both the owner of the login and the business. When no email can arrive, a phrase in `ADMIN_RESET_KEY` (hosting environment) works once instead: remove it afterwards.
- **Secrets** live in the hosting environment. The ones the dashboard keeps (email password, Stripe's signing secret, two step login) are locked with `secret_lock()`. They can't be read again if the database's address changes: set `APP_KEY` to a long random phrase before that, and enter them again.
- **Headers:** the website's are in its `vercel.json` (its `tools/stamp.py` keeps the fingerprints right), the dashboard's in `app/admin.php`, the API's in `app/api.php`.
- **What is served:** only `/admin` and `/api` (`Caddyfile`).

## Going live

The dashboard has a **Go live** page (Settings, Go live) that checks everything below by itself and connects Stripe's updates with one press. In order:

1. Vercel, this project, Environment Variables: the live `STRIPE_SECRET_KEY` and `STRIPE_PUBLISHABLE_KEY`, `MAIL_TRANSPORT=smtp`, and the `TWILIO_*` names when there is a Twilio account. Deploy again.
2. Dashboard, Go live: press Connect next to Stripe's updates.
3. Point the domain to the website's Vercel project, then set `SITE_URL` to it here and deploy again.
4. Dashboard, Settings, Connections: register the domain for Apple Pay.
5. Turn on two step login, send a test email and a test text, and place one real order with a small price, then refund it in Stripe.

## The admin dashboard (`/admin/`)

The menu is on the left on a computer and slides out on a phone.

- **Overview:** the next 7 days and today's schedule, upcoming shoots, orders that need attention, money owed and new messages.
- **Calendar** (`admin/calendar.php`, `app/schedule.php`): a month with every booking and whether it's paid, and the schedule of the chosen day: the hours of the shoot, the time kept free, the customer, the phone number and the address on a map. A day can be closed and opened again from here. Orders without a date are listed below it. "Make a private link" gives a calendar address (`api/calendar.php?k=...`, setting `calendar_feed`) for Google Calendar, Apple Calendar or Outlook; a new link ends the old one. Whoever has the link can read the bookings, so it's never shown anywhere else.
- **Orders and Bookings:** the same orders seen two ways: Orders by date placed with their payment, Bookings by shoot date. Search and filter; open one to change the date and time (it warns about clashes), change the price lines and travel fee, make or replace the invoice, email it again or send a reminder, change its due date, download its PDF, record a payment (cash, check and so on), see the payment history, cancel (an unpaid invoice is cancelled with it) or complete it, email the customer and keep notes.
- **Invoices:** every invoice with what is waiting to be paid, what is overdue and what came in this month, filters, PDFs and the latest payments.
- **Payments:** every payment, refund and dispute, with how it was paid.
- **Analytics** (`admin/analytics.php`): money received, orders, average order, customers who came back, services, days, cities and ways to pay, from the saved orders and payments. `admin/export.php` downloads the orders or the payments as a CSV file.
- **Services and prices:** every service, package, price, property size price and add on. Changes show on the booking form and the pricing page straight away. A package can be hidden without deleting it.
- **Website text:** the words on every page of the website, in plain boxes, page by page, with a search. Clearing a box brings back the original wording. Links are typed as `[words](address)`. Only changed text is stored (table `site_text`). The boxes come from `app/content-fields.json`, which the website's `tools/content-fields.py` writes: run it after changing text in the website's code, and commit both.
- **Documents:** every document and what it's for: Client Resources (under a heading), booking requirements (linked on the order page), the agreement, attachments to automatic emails, pre shoot instructions, or internal. Each can be for some services or some customers. Only the first two are public, and making one public asks for a confirmation. PDF or Word (.docx), up to 4 MB (Vercel's limit for one request). Files are kept in the database (table `documents`), because files saved on Vercel's servers don't last. Once a media services agreement is uploaded here, the booking page and emails link to it instead of the address in Settings.
- **Areas and travel:** area names, ZIP codes and fees.
- **Hours:** opening hours for each day, time slot length, gap between shoots, notice and days off.
- **Contacts / Inquiries:** contact form messages with their status, and a page for each customer with their orders, messages, payments and emails.
- **Automations:** see above. Workflows, Activity, Email templates and Timing.
- **Notifications:** who gets alerts, which ones, the email password, and the log of every email.
- **Settings:** business details, payment methods, Book now, pay later, who signs agreements and their signature, the deposit percent, sales tax, invoice number prefix, how customers can pay an invoice (shown on invoices), the address printed on invoices, connection checks (Stripe, Apple Pay, PayPal, email, with a test email button), passwords and admin logins.

The admin uses its own login (passwords are stored hashed), signs out after 4 hours idle, limits login attempts and protects every form against forged requests. See Security above.

## Hosting and setup

The booking system needs **PHP 8.1 or newer with MySQL** and HTTPS. Ordinary hosting such as Hostinger or hosting.com includes all of this, and both read `.htaccess`. Vercel and Netlify only serve files, so this code can't run there.

1. **Upload** the website's files and this repo's files into the same web folder (usually `public_html`), so `admin/`, `api/`, `app/` and `storage/` sit next to `index.html`. Make sure `storage/` can be written to by PHP.
2. **Database:** create a MySQL database and user in the hosting panel. The tables are created on the first visit, with the current prices, hours and areas.
3. **Settings:** copy `app/config.example.php` to `app/config.php` and fill it in: database, site address, email, Stripe and a one time `ADMIN_SETUP_KEY`. The same names can be set as environment variables in the hosting panel instead. `config.php` is never committed to git.
4. **First admin login:** open `/admin/`, enter the setup key, your name, email and a password (12 characters or more). Then delete `ADMIN_SETUP_KEY` from the settings. More logins can be added in Settings.
5. **Email:** for Google Workspace, turn on 2 Step Verification for media@completedroneimagery.com, create an app password and put it in `SMTP_PASS`, or paste it under Email password on the admin's Notifications page (it is checked with Google first, then stored encrypted in the database; `SMTP_PASS` wins when both are set). Then send a test alert from Notifications. That page also sets who gets alerts (up to 5 addresses), turns each kind of alert on or off, and keeps a log of every email with a button to send failed ones again. Gmail doesn't show a phone notification for mail an account sends to itself, so add a second address (such as the owner's own Gmail) for alerts on a phone.
6. **Stripe** (the company's existing account, test mode first): put the test secret key in `STRIPE_SECRET_KEY` and the test publishable key in `STRIPE_PUBLISHABLE_KEY` (it shows Stripe's card fields on the booking page). In Stripe, Developers, Webhooks, add the endpoint `https://completedroneimagery.com/api/stripe-webhook.php` with these events: `payment_intent.succeeded`, `payment_intent.payment_failed`, `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `checkout.session.expired`, `payment_intent.processing`, `payment_intent.partially_funded`, `charge.refunded`, `charge.dispute.created`, `charge.dispute.closed`. Put its signing secret in `STRIPE_WEBHOOK_SECRET`. Book once with Stripe's test card, check the booking turns paid, then swap in the live keys only once the client approves.
7. **Check:** in the admin, go through Hours, Areas and travel (ZIP codes and fees), and Services and prices. Then make one test booking each way and check that `https://completedroneimagery.com/app/config.php` shows "Forbidden".

## Deploy on Vercel

1. **New project** in Vercel from this repo (the Vercel GitHub app needs access to it). Vercel finds the `Dockerfile` and uses the Container preset; no build settings are needed.
2. **Database:** in the project, Storage, connect a Postgres database (Neon). It adds `DATABASE_URL` to the project. The tables are created on the first visit.
3. **Environment variables** (Settings, Environment Variables), then redeploy:
   - `APP_URL`: this project's address, for example `https://complete-drone-imagery-admin.vercel.app`
   - `SITE_URL`: the website's address, for example `https://complete-drone-imagery.vercel.app`
   - `ALLOWED_ORIGINS`: other website addresses allowed to book, for example the real domain and preview links (`https://completedroneimagery.com, https://complete-drone-imagery-*-media644s-projects.vercel.app`)
   - `ADMIN_SETUP_KEY`: a long phrase for creating the first admin login. Remove it once that login works
   - `MAIL_TRANSPORT`: `smtp` with the `SMTP_*` settings once the email app password is ready (until then `log`, and emails aren't sent)
   - `STRIPE_SECRET_KEY`, `STRIPE_PUBLISHABLE_KEY` and `STRIPE_WEBHOOK_SECRET` when Stripe is ready (the last one only when the webhook is added by hand: the Go live page does it with one press)
   - `TWILIO_ACCOUNT_SID`, `TWILIO_AUTH_TOKEN` and `TWILIO_FROM` (the number, or a messaging service that starts with MG) for texts about payments. US networks only deliver them from a number that is registered for business texts (A2P 10DLC)
   - `PAYPAL_CLIENT_ID`, `PAYPAL_SECRET`, `PAYPAL_WEBHOOK_ID` and `PAYPAL_MODE` (`sandbox` for tests, `live` once approved) when PayPal is ready (webhook address: this project's `/api/paypal-webhook.php`)
4. **First admin login:** open `/admin/` on this project's address, enter the setup key or code and create the login. Setup closes for good once an admin exists.
5. **Website:** the `cdi-api` tag on every page of the website holds this project's address.

Sessions are stored in the database, so a login works on every server instance. Nothing is written to the container's disk except saved test emails, which don't last.

## Testing on your own computer

Put a copy of the website and this repo together in one folder, then from that folder run PHP's own server with a test database file and emails saved instead of sent:

```bash
DB_DSN="sqlite:$PWD/storage/cdi.sqlite" MAIL_TRANSPORT=log ADMIN_SETUP_KEY=choose-a-local-key APP_URL=http://localhost:4174 php -S localhost:4174
```

Open http://localhost:4174/admin/ to create a local admin login. Saved emails appear in `storage/mail`. PHP's own server ignores `.htaccess`, so keep this to your own computer.

## Security

- Keys and passwords live only in `app/config.php` or the hosting panel's environment variables, never in git (`.gitignore` keeps `config.php` and `storage/` out).
- Card and bank details never reach this site: they are typed into Stripe's own fields or on PayPal's page, and messages from both are checked before they are believed.
- Every database query uses prepared statements. Admin passwords are stored hashed; logins are rate limited; every admin form has a token against forged requests; the admin sends strict security headers and is hidden from search engines.
- Booking and contact forms have a hidden field that catches spam robots, and are rate limited.
