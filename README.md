# Khmer-Fresh Food Shop: Backend API 🍜

REST API for the Khmer-Fresh restaurant ordering system, built with **Laravel**. It powers the customer storefront and the admin dashboard (POS, orders, payments, reservations).

> ⚠️ **Practice / portfolio project.** All data is fake. Payments are simulated.

🔗 **Live API:** https://food-shop-backend-xivl.onrender.com/api

⏳ Hosted on a free plan. If the server has been idle, the first request can take about 50 seconds while it wakes up.

🖥️ **Frontend repository:** https://github.com/Chana758/Food_Shop_API

🌐 **Live site:** https://food-shop-api.vercel.app

## ⚠️ Demo notice

- This is a demo with **fake data**. Data may be reset or deleted at any time.
- **Do not use real accounts.** Please don't register with your real email, phone number or password. Use the demo accounts below.
- **KHQR is demo only.** No real Bakong account or token is configured, so real payments cannot be made or confirmed.
- Emails are not sent in the demo (`MAIL_MAILER=log`).

## Demo accounts

| Role  | Email                    | Password        |
| ----- | ------------------------ | --------------- |
| Admin | `demo-admin@example.com` | `DemoAdmin@2026` |
| Staff | `demo-staff@example.com` | `DemoStaff@2026` |
| User  | `demo-user@example.com`  | `DemoUser@2026`  |

The demo accounts can use every page, but they can't delete, export or change accounts and settings (`ProtectDemo` middleware).

## Features

- Products and categories with discounts and stock tracking
- Orders, payments and receipts
- KHQR payment verification and POS payment flow (demo)
- Table reservations, tables and delivery
- Reviews, favorites and contact messages
- Staff and customer management
- Real-time events with Laravel Reverb
- Reports, scheduled backups and soft delete
- Role-based access (admin, staff, customer) with Laravel Sanctum
- Row locks, so two orders can't take the last item or the same table
- Feature tests for orders, payments, reservations and access rules

## Tech stack

| Layer      | Technology             |
| ---------- | ---------------------- |
| Backend    | Laravel, PHP           |
| Auth       | Laravel Sanctum        |
| Database   | Supabase (PostgreSQL)  |
| Real-time  | Laravel Reverb         |
| Deployment | Docker on Render       |

## Getting started

```bash
git clone https://github.com/Chana758/Food_Shop_Backend.git
cd Food_Shop_Backend

composer install
cp .env.example .env
php artisan key:generate

# Create a PostgreSQL database and set the DB_* values in .env, then:
php artisan migrate --seed     # tables, demo accounts and demo data
php artisan storage:link
php artisan serve              # http://127.0.0.1:8000/api/ping
```

Optional, in another terminal:

```bash
php artisan schedule:work      # cancels unpaid KHQR orders after 3 minutes
php artisan reverb:start       # live updates (set BROADCAST_DRIVER=reverb)
```

`migrate --seed` adds the demo data only when there are no products yet.

## Tests

```bash
php artisan test
```

The tests use an in-memory SQLite database, so they never touch your own data.

## Deploy (Render + Supabase)

Render builds the `Dockerfile`. On every start, `docker/start.sh` runs the migrations, adds the demo data if the database is empty and starts the scheduler.

| Variable | Value |
| --- | --- |
| `APP_KEY` | from `php artisan key:generate --show` (not your local key) |
| `APP_ENV` / `APP_DEBUG` | `production` / `false` |
| `APP_URL` | the Render address |
| `DB_CONNECTION` | `pgsql` |
| `DATABASE_URL` | the Supabase connection string (Session pooler) |
| `MAIL_MAILER` | `log` |

### Free plan notes

- Render's free plan puts the server to sleep after 15 minutes without traffic, and the first request then takes about a minute. The frontend calls `GET /api/ping` as soon as it opens and shows a "waking up" notice while it waits.
- A free pinger (for example cron-job.org) can keep it awake by calling `/api/ping` every 10 minutes. The ping also runs a small query, so the free Supabase project stays active.
- Render's disk is temporary: files uploaded to `storage/app/public` (product images, receipts, backups) are lost when the service restarts or redeploys.

## Security

- Never commit `.env` files. Real secrets belong only in your local `.env` or in your hosting provider's environment settings.
- Use your own Bakong account and token only on your local machine, never in a public repository.

## Author

**Chana** · [GitHub](https://github.com/Chana758)
