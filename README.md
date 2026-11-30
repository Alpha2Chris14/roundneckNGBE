# Commerce API: Laravel overlay (all 9 phases)

An international, Shopify-inspired e-commerce **API** (storefront + admin) built to the requirements doc.
This folder is an **overlay**: it contains everything *except* the Laravel framework itself, so you set up a fresh Laravel app and lay this on top.

> **Read this first.** I could syntax-check every PHP file (`php -l`) and cross-check routes, classes and imports, but I could not
> download Composer packages or boot Laravel in my sandbox, so **the test suite has never been run**.
> Expect to fix a handful of small things on your first `php artisan test`. The tests were written against the code path by path,
> so they should point you straight at any problem. See "Known gaps" at the bottom for what is *not* built.

## 1. Set up (about 10 minutes)

Requirements: PHP 8.3+, Composer 2, MySQL 8 (or PostgreSQL 15+), Redis (recommended), Node not needed.

```bash
./setup.sh my-shop-api        # creates a fresh Laravel app, installs Sanctum + HTMLPurifier, copies this overlay in
cd my-shop-api
# edit .env: DB_*, OWNER_EMAIL, OWNER_PASSWORD, PAYSTACK_SECRET_KEY, GOOGLE_CLIENT_ID, FRONTEND_URL
php artisan migrate --seed    # permissions, Owner account, starter roles, currencies, payment methods, shipping zones
php artisan db:seed --class=DemoSeeder   # optional: demo products with size x colour variants
php artisan test
php artisan serve             # API at http://localhost:8000/api/v1
php artisan queue:work        # webhooks, emails
php artisan schedule:work     # expiry, reconciliation, abandoned carts, rates...  (production: cron "* * * * * php artisan schedule:run")
```

Prefer to set it up by hand? Do exactly what `setup.sh` does: `composer create-project laravel/laravel`, `php artisan install:api`,
`composer require ezyang/htmlpurifier`, then copy these folders over the app (they replace `bootstrap/app.php`, `bootstrap/providers.php`, `routes/api.php`, `phpunit.xml` and `tests/TestCase.php`).
Targets Laravel 11 / 12.

Log in as the owner: `POST /api/v1/auth/login {"email": OWNER_EMAIL, "password": OWNER_PASSWORD}`. If you did not set `OWNER_PASSWORD`, the dev default is `ChangeMe-12345` and the account is flagged `must_change_password`.

## 2. What is where (phases map)

| Phase | What | Where |
|---|---|---|
| 0 Foundation | JSON errors, security headers, rate limiters, audit log, settings, CI, Docker | `bootstrap/app.php`, `app/Http/Middleware`, `app/Models/AuditLog.php`, `.github/`, `Dockerfile` |
| 1 Identity & RBAC | sign up, login, Google, reset, verify, sessions, 2FA (staff), invites, **dynamic roles/permissions** | `AuthController`, `RoleController`, `StaffController`, `PermissionService`, `app/Support/Permissions.php` |
| 2 Catalog | products, **variants (own SKU/price/images/stock)**, categories, SEO, inventory ledger, CSV import/export | `ProductService`, `InventoryService`, `Admin/Product*`, `ProductImportExportController` |
| 3 Storefront | browse, search, facets, cart (guest + merge), guest checkout, tracking, account after checkout | `Store/CatalogController`, `CartService`, `CheckoutService`, `OrderController` |
| 4 Shipping | **provider-agnostic** interface, live rates + zone fallback, shipments, tracking sync | `app/Contracts/ShippingProvider.php`, `app/Services/Shipping/*`, `ShipmentService` |
| 5 Payments | **Paystack + webhook**, **bank transfer + admin verification**, pluggable gateways, refunds, reconciliation | `app/Contracts/PaymentGateway.php`, `Services/Payments/*`, `Admin/PaymentController` |
| 6 Discounts/notifications/blog | discount engine, templates, in-app alerts, blog/pages | `DiscountService`, `NotificationService`, `Admin/ContentController` |
| 7 Dashboard/analytics/chat | overview, sales/product/customer/traffic/funnel/journey/payments/shipping/support/marketing reports, tracking, chat | `AnalyticsService`, `Admin/AnalyticsController`, `TrackingController`, `*SupportController` |
| 8 Hardening | tests, PII-redacting logs, k6 script, CI (audit, secrets, ZAP), production checklist | `tests/`, `app/Logging`, `loadtest/`, `docs/PRODUCTION.md`, `docs/SECURITY.md` |

All 178 endpoints are listed in [`docs/ENDPOINTS.md`](docs/ENDPOINTS.md). Step-by-step example flows are in [`docs/API-FLOWS.md`](docs/API-FLOWS.md).

## 3. Your requirements, answered

**Paystack:** `POST /checkout` creates the order as *pending / unpaid* and returns Paystack's `authorization_url`. The order only becomes **paid** when
`POST /webhooks/paystack` receives a correctly signed `charge.success`; the handler then **re-verifies with Paystack's API, checks amount and currency**, and is idempotent (replays are ignored). The browser redirect never marks anything paid. A scheduled job re-checks stuck payments in case a webhook was missed.

**Bank transfer:** admin adds the dedicated account number in `POST /admin/bank-accounts` (stored encrypted). Customer picks "Bank transfer", gets the account + a unique reference, can upload proof.
The order stays **pending** (`payment_status = pending_verification`) until an admin with `payments.verify_transfer` approves or rejects it in `GET /admin/payments/pending-transfers`. Partial amounts are supported (order stays pending with a balance due). Unpaid transfers auto-cancel after 48h (reminder at ~6h left); orders with proof waiting are never auto-cancelled.

**Statuses:** three fields instead of one, because "paid but not shipped" and "partially refunded" cannot be one value.
- Order: `pending, confirmed, processing, shipped, delivered, completed, on_hold, cancelled, failed, refunded`
- Payment: `unpaid, pending_verification, partially_paid, paid, failed, partially_refunded, refunded`
- Fulfilment: `unfulfilled, partially_fulfilled, fulfilled, returned`

Transitions are enforced by a state machine (`Order::TRANSITIONS` + guards in `OrderService`); skipping rules needs the separate `orders.override_transitions` permission.

**Variants:** `POST /admin/products` takes `options` (max 3, e.g. Size/Colour) and `variants`, each with its **own SKU, price, sale price, stock, images, barcode, weight**. A product with no options gets exactly one default variant.
`POST /admin/products/generate-variants` previews every combination with suggested SKUs. Variants used by orders are archived, never deleted; orders store snapshots.

**Roles:** permissions are `resource.action` strings declared in code (`app/Support/Permissions.php`), roles are created by the owner at runtime (`/admin/roles`) with any combination. The Owner role is protected; the last Owner cannot be removed; only an Owner can grant Owner.

## 4. Design rules worth knowing

- **Money = integers in minor units** (kobo/cents) + a currency code. Never floats. One `TotalsEngine` computes subtotal → discounts → shipping → tax → total for cart, checkout and invoices.
- **The client never sends a price.** Cart and checkout recompute everything server-side; shipping rates are re-resolved at checkout and the chosen rate id must be one the server offers.
- **Stock cannot be oversold:** reservation is an atomic conditional `UPDATE` (`on_hand - reserved >= qty`), reservations expire, stock is decremented only when payment is confirmed, and every change is in `inventory_movements`.
- **Provider-agnostic:** add a payment provider by implementing `PaymentGateway` + one line in `config/shop.php` + one `payment_methods` row. Add a carrier by implementing `ShippingProvider`.
- **Every admin route** is behind `auth:sanctum` + `staff` + a `permission:` check, which runs *before* route-model binding (so missing permission is always 403). A test walks every admin route and asserts a no-permission staff user gets 403.
- Staff tokens expire in 12h; 2FA (TOTP) is available for staff; login is throttled and locks after 5 failures.
- Guests are identified by a secret **order token** (in the confirmation email) or order number + email; order numbers alone reveal nothing.

## 5. Tests

`php artisan test` runs 145 tests (SQLite in memory by default; CI also runs the Feature suite against MySQL).
They cover auth, the permission matrix, variants, checkout, price tampering, last-item race, Paystack signature/replay/amount mismatch, bank-transfer flows, order state machine, shipping fallback, discounts and stacking, money rounding, analytics reconciliation, privacy rules for tracking, XSS/SQL-injection/IDOR/mass-assignment, audit immutability.
Security details: [`docs/SECURITY.md`](docs/SECURITY.md). Go-live checklist: [`docs/PRODUCTION.md`](docs/PRODUCTION.md).

## 6. Known gaps (be aware before launch)

Not built, on purpose or for time:
- **Tests not yet run** (see top). Verify the **Paystack** and **Shippo** request/response fields and the free **exchange-rate** endpoint against their current docs before enabling.
- **Image resizing/optimisation** is not implemented (originals are stored; validated, SVG rejected). Put a CDN/image service in front or add a queued job.
- **Translations (i18n)** of product/category/blog content are not implemented (only user `locale` and multi-currency). The schema is ready to add a translations table.
- **Analytics read live from indexed tables**, no pre-aggregated rollup tables yet. Fine to ~hundreds of thousands of orders; add daily rollups after that.
- **Search** is database `LIKE` behind a `SearchEngine` interface (swap in Meilisearch/Typesense later). Pagination is page-based, not cursor-based.
- Not included: gift cards/store credit, wishlists, digital-goods delivery, scoped (per-warehouse) permissions (columns exist, not enforced), per-location stock UI (one default location is used), Google Analytics import, saved/scheduled custom reports (a weekly summary email exists).
- `JSON LIKE` filters are portable across MySQL/PostgreSQL/SQLite, but the code was designed and linted for **MySQL**; run the suite on your production database type.
- Pen test, load test and DAST are **scripted/configured, not executed** (`loadtest/`, `.github/workflows/ci.yml`).
