# Deep Shot

Installable web app (PWA) where users pick a template, add their details and download a ready PNG.
Designs are rendered on the server, so template code never reaches the browser.

Built with Laravel 12 (PHP 8.2+) and MySQL/MariaDB. No Node build step.

## Folder map

```
Deep Short/
├── laravel/                  Backend (Laravel). Never web-accessible.
│   ├── app/
│   │   ├── Console/Commands/ Admin commands (device approve/reset, subscriptions, roles)
│   │   ├── Http/
│   │   │   ├── Controllers/
│   │   │   │   ├── Auth/       Login, Register, Device lock
│   │   │   │   └── Dashboard/  App pages and Account
│   │   │   └── Middleware/   Device cookie, device/session check, security headers
│   │   ├── Models/           User, Subscription, LoginActivity, DeviceChangeRequest
│   │   └── Security/         DeviceGuard (device lock + single session), FormGuard (bot traps), Activity (audit log)
│   ├── config/deepshot.php   App settings: device lock, login limits, plans, categories
│   ├── database/migrations/  Table definitions
│   ├── resources/views/
│   │   ├── layouts/          base, auth (login screens), app (bottom nav, top bar, sidebar)
│   │   ├── auth/             login, register, device-locked
│   │   ├── pages/            home, templates, designs, plans, account
│   │   ├── partials/         shared pieces (flash messages, install sheet, cards)
│   │   ├── components/       <x-icon> SVG icons
│   │   └── errors/           404, 419, 429, 500 ... pages
│   ├── routes/web.php        All URLs
│   └── .env                  Secrets (DB password, APP_KEY). Never commit.
│
└── public/                   Web root. The only folder the web server exposes.
    ├── index.php             Entry point (loads ../laravel)
    ├── assets/css/app.css    All styles (mobile first)
    ├── assets/js/app.js      Menu, install button, service worker, password tools
    ├── icons/                App icons
    ├── manifest.webmanifest  PWA manifest (install on phone/desktop)
    ├── sw.js                 Service worker (offline page, static cache only)
    └── offline.html
```

## Run locally (XAMPP)

1. Start MySQL from the XAMPP control panel.
2. From the `Deep Short` folder:

```bash
php laravel/artisan migrate
php laravel/artisan serve
```

3. Open http://localhost:8000

First-time setup on a new machine: `cd laravel`, `composer install`, copy `.env.example` to `.env`, set the `DB_*` values, then `php artisan key:generate`.

## Security built in

| Protection | How |
|---|---|
| Account locked to one device | Encrypted HttpOnly device cookie; only its HMAC is stored. Other devices are refused until an admin approves a device change. The token changes every 15 minutes; if an old copy is used on a second phone, every session ends and the admin sees a "Shared" flag. |
| One active session | Every login rotates a session key; older sessions are signed out on their next request. |
| Brute-force protection | 5 wrong passwords per number+IP, 10 per account, 25 per IP → 15-minute lock. |
| Password storage | Argon2id hashing. Constant-time check so attackers cannot tell which numbers have accounts. |
| Bot sign-ups | Honeypot field + minimum form time + rate limits. |
| Browser hardening | Strict Content-Security-Policy, no framing (clickjacking), nosniff, HSTS on HTTPS, CSRF on every form, encrypted sessions. |
| Private pages | Signed-in pages are `no-store`; the service worker never caches them. |
| Template protection | Templates stay in `laravel/` and are rendered to PNG on the server. |
| Audit log | Every login, failure, block and device change is recorded (shown on the Account page). |

## Admin commands

Run from `Deep Short/laravel`:

```bash
php artisan deepshot:device-requests                 # list pending device changes
php artisan deepshot:device-approve 3                # approve request #3
php artisan deepshot:device-reset 03001234567      # unlink device; next login binds a new one
php artisan deepshot:subscribe 03001234567 monthly --note="Easypaisa ref 123"
php artisan deepshot:user 03001234567 admin          # admin | owner | user | suspend | activate
php artisan deepshot:create-admin                    # new admin, or a new password for an admin (hidden typing)
php artisan deepshot:backup                          # database backup now (--list to only list them)
```

## Going live (any hosting)

Full steps are in **Installation Guide.txt** (cPanel, VPS, domain/HTTPS, moving templates, updates, problems).
Short version, on the server:

```bash
cd ~/deepshot            # the folder with install.sh, laravel/ and public/ (outside public_html)
bash install.sh          # first install: checks PHP, libraries, .env, tables, web folder, first admin, cron
bash install.sh --update # after new code
```
