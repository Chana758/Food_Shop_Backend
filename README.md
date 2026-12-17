# Khmer-Fresh — Restaurant Ordering API

REST API for **Khmer-Fresh**, a demo restaurant that serves Khmer food, drinks and coffee.
It runs the customer storefront and the admin panel: menu, orders, POS, payments, reservations, deliveries and reports.

![PHP](https://img.shields.io/badge/PHP-8.4-777BB4?logo=php&logoColor=white)
![Laravel](https://img.shields.io/badge/Laravel-10-FF2D20?logo=laravel&logoColor=white)
![PostgreSQL](https://img.shields.io/badge/PostgreSQL-4169E1?logo=postgresql&logoColor=white)

- **Live demo:** [food-shop-api.vercel.app](https://food-shop-api.vercel.app) ([API status](https://khmer-fresh-api.onrender.com/api/ping)). The free API server sleeps when nobody uses it, so the first visit can take about a minute.
- **Frontend (React):** [Chana758/Food_Shop_API](https://github.com/Chana758/Food_Shop_API)
- **Try it:** the login page has a button for each demo account: *Customer*, *Staff* and *Admin*.

**In short**

- Prices, discounts and totals are calculated on the server, never taken from the browser.
- No overselling and no double bookings: stock and tables are checked with the rows locked.
- Role-based access for customers, staff and admins.
- Feature tests for orders, payments, reservations and access rules.

> **Practicum project.** Started at the Royal University of Phnom Penh in a team of three; I wrote the backend and the frontend. Later I improved it and put it online for my portfolio.
>
> **Demo only.** All data is invented and no real payment is possible. Please don't enter your real details.

![Khmer-Fresh home page](https://raw.githubusercontent.com/Chana758/Food_Shop_API/main/docs/screenshots/home.jpg)

---

## Contents

- [Features](#features)
- [Screenshots](#screenshots)
- [Demo accounts](#demo-accounts)
- [Tech stack](#tech-stack)
- [How it is built](#how-it-is-built)
- [Getting started](#getting-started)
- [API overview](#api-overview)
- [Tests](#tests)
- [Deployment](#deployment)
- [Author](#author)

---

## Features

### For customers
- **Account:** register, log in with a Bearer token (Sanctum) and change the password. Login and register are rate limited.
- **Menu:** categories, search, discounts with an end date, and stock.
- **Orders:** delivery fee and free-delivery limit from the server; a pending order can be cancelled, and the stock goes back.
- **Reviews** only from customers who bought the dish; admins can hide or delete them.
- **Table reservations** in Cambodia time that never overlap, favourites and notifications.

### For staff and admins
- **Orders and kitchen:** pending, cooking, served, paid.
- **POS:** dine-in and takeaway orders paid by cash, card or KHQR (demo).
- **Payments:** confirm, reject (the stock goes back) and refund.
- **Delivery:** riders, assignment, status and photo proof.
- Products and categories with a trash, tables, staff, customers, contact messages, reports, settings and database backups.

### Built to be safe
- Stock is taken inside a transaction with the product rows locked (`lockForUpdate`).
- A KHQR payment counts only when Bakong confirms the right amount, currency and account.
- Paid, refunded and cancelled orders are final.
- `ProtectDemo` keeps the shared demo accounts from deleting, exporting or locking others out.

---

## Screenshots

The admin panel of the [React frontend](https://github.com/Chana758/Food_Shop_API), which runs on this API (invented demo data):

| Dashboard | POS |
|---|---|
| ![Admin dashboard](https://raw.githubusercontent.com/Chana758/Food_Shop_API/main/docs/screenshots/admin-dashboard.jpg) | ![POS terminal](https://raw.githubusercontent.com/Chana758/Food_Shop_API/main/docs/screenshots/admin-pos.jpg) |

---

## Demo accounts

| Role | Email | Password |
|---|---|---|
| Admin | `demo-admin@example.com` | `DemoAdmin@2026` |
| Staff | `demo-staff@example.com` | `DemoStaff@2026` |
| Customer | `demo-user@example.com` | `DemoUser@2026` |

---

## Tech stack

| Area | Tools |
|---|---|
| Language and framework | PHP 8.4, Laravel 10 |
| Database | PostgreSQL (SQLite in memory for tests) |
| Auth | Laravel Sanctum (Bearer tokens) and role middleware |
| Payments | Bakong Open API for KHQR (off in the demo) |
| Live updates | Laravel Reverb (optional) |
| Backups | spatie/laravel-backup |
| Hosting | Render (with a Dockerfile), Neon PostgreSQL |

---

## How it is built

```mermaid
flowchart LR
    Shop[React shop and admin] -->|REST, Bearer token| API[Laravel API]
    API --> DB[(PostgreSQL)]
    Cron[Scheduler] -->|cancels unpaid KHQR orders| API
    API -->|Was this QR paid?| Bakong[Bakong Open API]
    API -.->|live updates, optional| Reverb[Laravel Reverb]
    Reverb -.-> Shop
```

```
app/
├── Console/Commands/   # cancels KHQR orders that were never paid
├── Events/             # live updates: order, payment, reservation, contact
├── Http/Controllers/   # storefront, staff and admin endpoints
├── Http/Middleware/    # roles, blocked accounts, demo protection
├── Mail/               # reservation status, contact replies
├── Models/             # Product, Order, Payment, Reservation, Rider …
└── Services/           # BakongService, InventoryService
database/seeders/       # demo restaurant (menu in demo/catalog.json)
docker/start.sh         # start-up steps on the server
render.yaml             # Render Blueprint
```

---

## Getting started

Requires PHP 8.4, Composer and PostgreSQL.

```bash
git clone https://github.com/Chana758/Food_Shop_Backend.git
cd Food_Shop_Backend
composer install
cp .env.example .env
php artisan key:generate
```

Create a PostgreSQL database and fill in the `DB_*` values in `.env`, then:

```bash
php artisan migrate --seed     # tables, demo accounts and demo data
php artisan storage:link
php artisan serve              # http://127.0.0.1:8000/api/ping
```

Optional, each in its own terminal:

```bash
php artisan schedule:work      # cancels unpaid KHQR orders after 3 minutes
php artisan reverb:start       # live updates (set BROADCAST_DRIVER=reverb)
```

The seeder never touches a menu of your own. Secrets live only in `.env`, which is never committed.

---

## API overview

All endpoints start with `/api`. Protected endpoints need `Authorization: Bearer <token>`.

| Who | Endpoints |
|---|---|
| Public | `GET /categories`, `/products`, `/products/{id}`, `/search`, `/reviews`, `/tables`, `/pricing`, `/ping` |
| Guest | `POST /register`, `/login`, `/contacts` |
| Customer | `/orders`, `/orders/{id}/cancel`, `/orders/khqr`, `/payments`, `/reservations`, `/reviews`, `/favorites`, `/notifications` |
| Staff and admin | `/admin/dashboard-stats`, `/admin/orders`, `/admin/payments`, `/admin/reservations`, `/admin/contacts`, `/admin/reviews`, `/admin/reports/stats` |
| Admin | `/products`, `/categories` and `/tables` (change), `/admin/riders`, `/admin/staff`, `/admin/customers`, `/admin/backups` |

---

## Tests

```bash
php artisan test
```

They run on SQLite in memory and never touch your database or call Bakong.

---

## Deployment

The free demo runs on Render and Neon:

1. Create a [Neon](https://neon.com) project in **Singapore** and copy the connection string (without connection pooling).
2. On Render choose **New > Blueprint**, pick this repository and paste the string as `DATABASE_URL`. [`render.yaml`](render.yaml) sets everything else.

On every start, [`docker/start.sh`](docker/start.sh) runs the migrations, adds missing demo dishes and starts the scheduler.

Good to know about the free plan:
- The server sleeps after 15 minutes without traffic. A free pinger such as cron-job.org can keep it awake with `GET /api/ping` every 10 minutes.
- Uploaded files are lost when the server restarts.

---

## Author

**Sam Channa** — ITE student at the Royal University of Phnom Penh

- GitHub: [@Chana758](https://github.com/Chana758)
- Email: csam26176@gmail.com
