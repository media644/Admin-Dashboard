# Complete Drone Imagery: booking system and admin dashboard

The PHP side of completedroneimagery.com: online booking, invoices (numbered, with PDFs), payments and their history, Stripe card payments, emails, the contact form and the admin dashboard at `/admin/`. Data is kept in a MySQL or Postgres database (SQLite for local testing).

The website's pages (HTML, CSS, JavaScript) are in the separate repo `media644/Complete-Drone-Imagery`; the pages that use this code (`order.html`, `pricing.html`, `contact.html`) are on its `php-booking` branch until launch. **On the hosting, both repos go into the same web folder** (usually `public_html`), because the pages talk to `api/` on the same site. The website's `.htaccess` adds HTTPS, redirects and caching.

## Folders

- `app/`: the code behind everything (database and its tables, prices and open times, Stripe, emails, admin layout) and `config.example.php`. Blocked from visitors by its `.htaccess`.
- `api/`: what the pages talk to:
  - `catalog.php`: services, packages, add ons, areas and payment options
  - `slots.php`: open dates and start times for a package in a month
  - `book.php`: makes a booking (prices are worked out here, never taken from the browser)
  - `booking.php`: a booking's details for its confirmation screen (needs the private link)
  - `pay.php`: pay an invoice online by card, pay again by card, or switch to an invoice
  - `invoice.php`: the customer's invoice as a PDF (from the link on their booking page and in emails)
  - `contact.php`: the contact form
  - `content.php`: website text changed in the admin, and the Resources page's documents
  - `document.php`: opens or downloads one of those documents
  - `stripe-webhook.php`: Stripe tells the site about payments here
- `admin/`: the admin dashboard.
- `storage/`: saved test emails, and the database file when SQLite is used for testing. Blocked from visitors.

It runs in two ways:

- **On Vercel**, as its own project, from the `Dockerfile` (PHP 8.4 with the FrankenPHP web server), with Vercel's Postgres (Neon) as the database. The website stays a separate Vercel project and its pages call this one at its address (the `cdi-api` tag on every page). See "Deploy on Vercel" below.
- **On ordinary PHP hosting** (PHP 8.1 or newer with MySQL, such as Hostinger or hosting.com), in the same web folder as the website. See "Hosting and setup" below.

## How booking works

Booking runs on the site itself. The website no longer links to the Aryeo customer portal.

- **Booking steps** (`order.html`): service, package (with property size and add ons where they apply), date and time, details and shoot address, review. The customer agrees to the Media Services Agreement and chooses how to pay.
- **Open times** come from the hours in the admin (Monday to Saturday, 9:00 AM to 5:00 PM to start with), each package's shoot length, the gap between shoots, the notice needed (24 hours) and how far ahead people can book (90 days). Days off can be blocked. Two people can never book overlapping times. Times are Eastern Time.
- **Prices are worked out on the server** from the database, never taken from the browser.
- **Travel fees:** each area in the admin has ZIP codes and a fee. A ZIP that matches an area picks it; otherwise the customer picks one. An area with no fee set, or "somewhere else", books as a request: the time is held, the total shows "To be confirmed", and the company sets the price in the admin and sends the invoice.
- **Pay by card:** the customer types their card into Stripe's own fields (the Payment Element) in the booking page's Payment step, styled in the site's black and white, so card details go straight to Stripe and never touch this site. Without `STRIPE_PUBLISHABLE_KEY`, card payers go to Stripe's checkout page instead. The time is held for 40 minutes while they pay. Stripe tells the site when it's paid (`api/stripe-webhook.php`), the booking is confirmed and a receipt is emailed. If the card is declined they can try again or switch to an invoice; a payment left unfinished is cancelled and its time released.
- **Pay by invoice:** the booking is confirmed straight away and gets its own invoice: a number that counts up each year (INV-2026-0001, the prefix is set in the admin), a due date (7 days, set in the admin) and a PDF in the site's black and white style. The confirmation email carries the PDF. The customer's booking page shows the invoice, a PDF link and, with Stripe connected, a button to pay what is owed by card on Stripe's page.
- **Payment status:** Unpaid, Pending (invoiced, waiting for the money), Overdue (past the due date, worked out by itself), Paid, plus Refunded and Payment failed from Stripe. Every payment (card online, or check, cash, bank transfer recorded in the admin) is kept, so part payments add up and each booking has a payment history. Paying in full confirms the booking and emails a receipt with the paid invoice.
- **Emails:** the customer gets a confirmation (and a receipt when paid, and a note when the booking is rescheduled, cancelled or completed). The company gets every new booking and contact message, with reply going to the customer.

## The admin dashboard (`/admin/`)

- **Dashboard:** upcoming shoots, bookings that need attention, unpaid bookings, new messages.
- **Bookings:** search and filter; open one to change the date and time (it warns about clashes), change the price lines and travel fee, make or replace the invoice, email it again or send a reminder, change its due date, download its PDF, record a payment (cash, check and so on), see the payment history, cancel (an unpaid invoice is cancelled with it) or complete it, email the customer and keep notes.
- **Invoices:** every invoice with what is waiting to be paid, what is overdue and what came in this month, filters, PDFs and the latest payments.
- **Services and prices:** every service, package, price, property size price and add on. Changes show on the booking form and the pricing page straight away. A package can be hidden without deleting it.
- **Website text:** the words on every page of the website, in plain boxes, page by page, with a search. Clearing a box brings back the original wording. Links are typed as `[words](address)`. Only changed text is stored (table `site_text`). The boxes come from `app/content-fields.json`, which the website's `tools/content-fields.py` writes: run it after changing text in the website's code, and commit both.
- **Documents:** the files on the Resources page. Replace a file, add a document, change its name, description or order, or hide it. A document without a file isn't listed on the website. PDF or Word (.docx), up to 4 MB (Vercel's limit for one request). Files are kept in the database (table `documents`), because files saved on Vercel's servers don't last. Once a media services agreement is uploaded here, the booking page and emails link to it instead of the address in Settings.
- **Areas and travel:** area names, ZIP codes and fees.
- **Hours:** opening hours for each day, time slot length, gap between shoots, notice and days off.
- **Inquiries:** contact form messages.
- **Settings:** business details, payment options, invoice number prefix, due days, how customers can pay an invoice (shown on invoices), the address printed on invoices, connection checks (Stripe, email, with a test email button), passwords and admin logins.

The admin uses its own login (passwords are stored hashed), signs out after 4 hours idle, limits login attempts and protects every form against forged requests.

## Hosting and setup

The booking system needs **PHP 8.1 or newer with MySQL** and HTTPS. Ordinary hosting such as Hostinger or hosting.com includes all of this, and both read `.htaccess`. Vercel and Netlify only serve files, so this code can't run there.

1. **Upload** the website's files and this repo's files into the same web folder (usually `public_html`), so `admin/`, `api/`, `app/` and `storage/` sit next to `index.html`. Make sure `storage/` can be written to by PHP.
2. **Database:** create a MySQL database and user in the hosting panel. The tables are created on the first visit, with the current prices, hours and areas.
3. **Settings:** copy `app/config.example.php` to `app/config.php` and fill it in: database, site address, email, Stripe and a one time `ADMIN_SETUP_KEY`. The same names can be set as environment variables in the hosting panel instead. `config.php` is never committed to git.
4. **First admin login:** open `/admin/`, enter the setup key, your name, email and a password (12 characters or more). Then delete `ADMIN_SETUP_KEY` from the settings. More logins can be added in Settings.
5. **Email:** for Google Workspace, turn on 2 Step Verification for media@completedroneimagery.com, create an app password and put it in `SMTP_PASS`. Then open Notifications in the admin and send a test alert. That page also sets who gets alerts (up to 5 addresses), turns each kind of alert on or off, and keeps a log of every email with a button to send failed ones again. Gmail doesn't show a phone notification for mail an account sends to itself, so add a second address (such as the owner's own Gmail) for alerts on a phone.
6. **Stripe** (the company's existing account, test mode first): put the test secret key in `STRIPE_SECRET_KEY` and the test publishable key in `STRIPE_PUBLISHABLE_KEY` (it shows Stripe's card fields on the booking page). In Stripe, Developers, Webhooks, add the endpoint `https://completedroneimagery.com/api/stripe-webhook.php` with these events: `payment_intent.succeeded`, `payment_intent.payment_failed`, `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `checkout.session.expired`, `charge.refunded`. Put its signing secret in `STRIPE_WEBHOOK_SECRET`. Book once with Stripe's test card, check the booking turns paid, then swap in the live keys only once the client approves.
7. **Check:** in the admin, go through Hours, Areas and travel (ZIP codes and fees), and Services and prices. Then make one test booking each way and check that `https://completedroneimagery.com/app/config.php` shows "Forbidden".

## Deploy on Vercel

1. **New project** in Vercel from this repo (the Vercel GitHub app needs access to it). Vercel finds the `Dockerfile` and picks the Container preset; no build settings are needed.
2. **Database:** in the project, Storage, connect a Postgres database (Neon). It adds `DATABASE_URL` to the project. The tables are created on the first visit.
3. **Environment variables** (Settings, Environment Variables), then redeploy:
   - `APP_URL`: this project's address, for example `https://complete-drone-imagery-admin.vercel.app`
   - `SITE_URL`: the website's address, for example `https://complete-drone-imagery.vercel.app`
   - `ALLOWED_ORIGINS`: other website addresses allowed to book, for example the real domain and preview links (`https://completedroneimagery.com, https://complete-drone-imagery-*-media644s-projects.vercel.app`)
   - `ADMIN_SETUP_KEY` (optional): a long phrase for creating the first admin login. Without it, the one-time code whose SHA-256 is `ADMIN_SETUP_HASH` in the `Dockerfile` works instead (the code itself is never in the repo)
   - `MAIL_TRANSPORT`: `smtp` with the `SMTP_*` settings once the email app password is ready (until then `log`, and emails aren't sent)
   - `STRIPE_SECRET_KEY`, `STRIPE_PUBLISHABLE_KEY` and `STRIPE_WEBHOOK_SECRET` when Stripe is ready (webhook address: this project's `/api/stripe-webhook.php`)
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
- Card details never reach this site: card payments happen on Stripe's checkout page, and Stripe's messages are checked against the webhook signing secret.
- Every database query uses prepared statements. Admin passwords are stored hashed; logins are rate limited; every admin form has a token against forged requests; the admin sends strict security headers and is hidden from search engines.
- Booking and contact forms have a hidden field that catches spam robots, and are rate limited.
