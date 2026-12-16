# Complete Drone Imagery: booking system and admin dashboard

The PHP side of completedroneimagery.com: online booking, Stripe card payments and invoices, emails, the contact form and the admin dashboard at `/admin/`. Data is kept in a MySQL database.

The website's pages (HTML, CSS, JavaScript) are in the separate repo `media644/Complete-Drone-Imagery`; the pages that use this code (`order.html`, `pricing.html`, `contact.html`) are on its `php-booking` branch until launch. **On the hosting, both repos go into the same web folder** (usually `public_html`), because the pages talk to `api/` on the same site. The website's `.htaccess` adds HTTPS, redirects and caching.

## Folders

- `app/`: the code behind everything (database and its tables, prices and open times, Stripe, emails, admin layout) and `config.example.php`. Blocked from visitors by its `.htaccess`.
- `api/`: what the pages talk to:
  - `catalog.php`: services, packages, add ons, areas and payment options
  - `slots.php`: open dates and start times for a package in a month
  - `book.php`: makes a booking (prices are worked out here, never taken from the browser)
  - `booking.php`: a booking's details for its confirmation screen (needs the private link)
  - `pay.php`: pay again by card, or switch to an invoice
  - `contact.php`: the contact form
  - `stripe-webhook.php`: Stripe tells the site about payments here
- `admin/`: the admin dashboard.
- `storage/`: saved test emails, and the database file when SQLite is used for testing. Blocked from visitors.

It runs in two ways:

- **On Vercel**, as its own project, from the `Dockerfile` (PHP 8.4 with the FrankenPHP web server), with Vercel's Postgres (Neon) as the database. The website stays a separate Vercel project and its pages call this one at its address (the `cdi-api` tag in `order.html`, `pricing.html` and `contact.html`). See "Deploy on Vercel" below.
- **On ordinary PHP hosting** (PHP 8.1 or newer with MySQL, such as Hostinger or hosting.com), in the same web folder as the website. See "Hosting and setup" below.

## How booking works

Booking runs on the site itself. Aryeo stays for what happens after the shoot: the customer portal and photo delivery (the order page links to the portal login).

- **Booking steps** (`order.html`): service, package (with property size and add ons where they apply), date and time, details and shoot address, review. The customer agrees to the Media Services Agreement and chooses how to pay.
- **Open times** come from the hours in the admin (Monday to Saturday, 9:00 AM to 5:00 PM to start with), each package's shoot length, the gap between shoots, the notice needed (24 hours) and how far ahead people can book (90 days). Days off can be blocked. Two people can never book overlapping times. Times are Eastern Time.
- **Prices are worked out on the server** from the database, never taken from the browser.
- **Travel fees:** each area in the admin has ZIP codes and a fee. A ZIP that matches an area picks it; otherwise the customer picks one. An area with no fee set, or "somewhere else", books as a request: the time is held, the total shows "To be confirmed", and the company sets the price in the admin and sends the invoice.
- **Pay by card:** the customer pays on Stripe's own checkout page, so card details never touch this site. The time is held for 40 minutes while they pay. Stripe tells the site when it's paid (`api/stripe-webhook.php`), the booking is confirmed and a receipt is emailed. If they leave checkout, the booking page lets them pay again or switch to an invoice.
- **Pay by invoice:** the booking is confirmed straight away. With Stripe connected, a Stripe invoice (due in 7 days, set in the admin) is emailed with a pay link. Without Stripe, the company sends the invoice itself and marks it paid in the admin.
- **Emails:** the customer gets a confirmation (and a receipt when paid, and a note when the booking is rescheduled, cancelled or completed). The company gets every new booking and contact message, with reply going to the customer.

## The admin dashboard (`/admin/`)

- **Dashboard:** upcoming shoots, bookings that need attention, unpaid bookings, new messages.
- **Bookings:** search and filter; open one to change the date and time (it warns about clashes), change the price lines and travel fee, send a Stripe invoice, mark paid (cash, check and so on), cancel or complete it, email the customer and keep notes.
- **Services and prices:** every service, package, price, property size price and add on. Changes show on the booking form and the pricing page straight away. A package can be hidden without deleting it.
- **Areas and travel:** area names, ZIP codes and fees.
- **Hours:** opening hours for each day, time slot length, gap between shoots, notice and days off.
- **Inquiries:** contact form messages.
- **Settings:** business details, payment options, connection checks (Stripe, email, with a test email button), passwords and admin logins.

The admin uses its own login (passwords are stored hashed), signs out after 4 hours idle, limits login attempts and protects every form against forged requests.

## Hosting and setup

The booking system needs **PHP 8.1 or newer with MySQL** and HTTPS. Ordinary hosting such as Hostinger or hosting.com includes all of this, and both read `.htaccess`. Vercel and Netlify only serve files, so this code can't run there.

1. **Upload** the website's files and this repo's files into the same web folder (usually `public_html`), so `admin/`, `api/`, `app/` and `storage/` sit next to `index.html`. Make sure `storage/` can be written to by PHP.
2. **Database:** create a MySQL database and user in the hosting panel. The tables are created on the first visit, with the current prices, hours and areas.
3. **Settings:** copy `app/config.example.php` to `app/config.php` and fill it in: database, site address, email, Stripe and a one time `ADMIN_SETUP_KEY`. The same names can be set as environment variables in the hosting panel instead. `config.php` is never committed to git.
4. **First admin login:** open `/admin/`, enter the setup key, your name, email and a password (12 characters or more). Then delete `ADMIN_SETUP_KEY` from the settings. More logins can be added in Settings.
5. **Email:** for Google Workspace, turn on 2 Step Verification for media@completedroneimagery.com, create an app password and put it in `SMTP_PASS`. Send a test email from Settings in the admin.
6. **Stripe** (the company's existing account, test mode first): put the test secret key in `STRIPE_SECRET_KEY`. In Stripe, Developers, Webhooks, add the endpoint `https://completedroneimagery.com/api/stripe-webhook.php` with these events: `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.expired`, `invoice.paid`, `invoice.payment_failed`, `invoice.voided`, `charge.refunded`. Put its signing secret in `STRIPE_WEBHOOK_SECRET`. Book once with Stripe's test card, check the booking turns paid, then swap in the live keys only once the client approves.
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
   - `STRIPE_SECRET_KEY` and `STRIPE_WEBHOOK_SECRET` when Stripe is ready (webhook address: this project's `/api/stripe-webhook.php`)
4. **First admin login:** open `/admin/` on this project's address, enter the setup key or code and create the login. Setup closes for good once an admin exists.
5. **Website:** the `cdi-api` tag in the website's `order.html`, `pricing.html` and `contact.html` holds this project's address.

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
