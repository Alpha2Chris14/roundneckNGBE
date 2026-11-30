# Production readiness checklist (Phase 8)

**Config**
- [ ] `APP_ENV=production`, `APP_DEBUG=false`, strong `APP_KEY` (back it up: encrypted columns depend on it)
- [ ] HTTPS only (HSTS is sent on secure requests), `TRUSTED_PROXIES` set to your load balancer, `CORS_ALLOWED_ORIGINS` limited to your two front-ends
- [ ] `OWNER_EMAIL` / `OWNER_PASSWORD` set before the first seed, then remove the password from the environment; enable 2FA for the Owner
- [ ] `php artisan config:cache route:cache event:cache view:cache` in the deploy
- [ ] `QUEUE_CONNECTION=redis`, `CACHE_STORE=redis`, `SESSION_DRIVER=redis`; `FILESYSTEM`: `SHOP_MEDIA_DISK=s3` for product images
- [ ] Real mail provider; SPF/DKIM/DMARC on the sending domain

**Processes** (see `docker-compose.yml`)
- [ ] Web (php-fpm + nginx), **queue worker** under a supervisor (webhooks and emails depend on it), **scheduler** (`schedule:run` every minute)
- [ ] Optional: Laravel Horizon for queue visibility; Reverb/Pusher if you want real-time chat (`BROADCAST_CONNECTION`)

**Data**
- [ ] Automated encrypted DB backups + a **tested restore** (time it). Backup the private disk (`payment-proofs/`) too
- [ ] Indexes reviewed with `EXPLAIN` on the analytics queries once you have realistic volume
- [ ] Run `php artisan test` on the same DB engine you deploy (CI runs MySQL)

**Observability**
- [ ] Sentry (or similar) for exceptions; uptime check on `/up`; alerts on: queue depth, failed jobs, payment failure rate, webhook errors (`webhook_events.error`), 5xx rate
- [ ] Logs ship to a central store; PII/secret redaction is already applied by `RedactProcessor`
- [ ] Dashboard "needs attention" counts are your daily ops view: pending transfers, orders to fulfil, low stock, unanswered chats

**Performance**
- [ ] `k6 run loadtest/catalog-and-checkout.js` against staging (targets in the file); tune opcache, DB pool, Redis
- [ ] CDN in front of product images; consider HTTP caching for `GET /products` and `/categories` at the edge

**Runbooks**
- *Webhook outage / missed payments:* `php artisan shop:reconcile-payments` re-verifies pending Paystack payments (runs every 15 min anyway). Check `webhook_events` where `processed_at IS NULL`.
- *Order stuck pending:* check `payments.status`; for transfers use the pending-transfers queue; the expiry job cancels unpaid orders after their window and releases stock.
- *Payment arrived for a cancelled order:* staff get an alert (`payment.attention`); refund it or reopen with an authorised override.
- *Oversold / wrong stock:* `GET /admin/inventory/{variant}/movements` is the full ledger; fix with a reasoned adjustment.
- *Rollback:* migrations are additive; deploy previous release, keep the DB. Never run `migrate:fresh` in production.

**Launch gate:** no critical/high security findings open, restore drill done, rollback rehearsed, alerts verified by triggering each once.
