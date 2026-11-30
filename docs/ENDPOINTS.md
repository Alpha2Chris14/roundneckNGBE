# Endpoint reference

Generated from `routes/api.php`. Base URL: `/api/v1`. `perm` = required staff permission (admin routes). 


## Storefront / customer / webhooks

| Method | Path | Permission | Rate limit |
|---|---|---|---|
| POST | `/api/v1/webhooks/{provider}` |  | webhook |

## Auth

| Method | Path | Permission | Rate limit |
|---|---|---|---|
| POST | `/api/v1/auth/register` |  |  |
| POST | `/api/v1/auth/login` |  |  |
| POST | `/api/v1/auth/google` |  |  |
| POST | `/api/v1/auth/forgot-password` |  |  |
| POST | `/api/v1/auth/reset-password` |  |  |
| POST | `/api/v1/auth/accept-invite` |  |  |
| GET | `/api/v1/auth/email/verify/{id}/{hash}` |  |  |
| POST | `/api/v1/auth/logout` |  |  |
| GET | `/api/v1/auth/me` |  |  |
| PUT | `/api/v1/auth/me` |  |  |
| DELETE | `/api/v1/auth/me` |  |  |
| POST | `/api/v1/auth/email/resend` |  | auth |
| PUT | `/api/v1/auth/password` |  |  |
| GET | `/api/v1/auth/sessions` |  |  |
| DELETE | `/api/v1/auth/sessions/{id}` |  |  |
| POST | `/api/v1/auth/2fa/enable` |  |  |
| POST | `/api/v1/auth/2fa/confirm` |  |  |
| DELETE | `/api/v1/auth/2fa` |  |  |

## Storefront / customer / webhooks

| Method | Path | Permission | Rate limit |
|---|---|---|---|
| GET | `/api/v1/store` |  |  |
| GET | `/api/v1/categories` |  |  |
| GET | `/api/v1/collections` |  |  |
| GET | `/api/v1/collections/{slug}/products` |  |  |
| GET | `/api/v1/products` |  | search |
| GET | `/api/v1/products/featured` |  |  |
| GET | `/api/v1/products/suggest` |  | search |
| GET | `/api/v1/products/{slug}` |  |  |
| GET | `/api/v1/products/{slug}/related` |  |  |
| GET | `/api/v1/products/{slug}/reviews` |  |  |
| POST | `/api/v1/products/{slug}/reviews` |  |  |
| GET | `/api/v1/blog` |  |  |
| GET | `/api/v1/blog/{slug}` |  |  |
| GET | `/api/v1/pages/{slug}` |  |  |
| GET | `/api/v1/sitemap` |  |  |
| GET | `/api/v1/feed` |  |  |
| POST | `/api/v1/t` |  | analytics |
| GET | `/api/v1/cart` |  |  |
| PUT | `/api/v1/cart` |  |  |
| POST | `/api/v1/cart/items` |  |  |
| PATCH | `/api/v1/cart/items/{variantId}` |  |  |
| DELETE | `/api/v1/cart/items/{variantId}` |  |  |
| POST | `/api/v1/cart/coupon` |  | coupon |
| DELETE | `/api/v1/cart/coupon` |  |  |
| POST | `/api/v1/checkout/shipping-rates` |  |  |
| GET | `/api/v1/checkout/payment-methods` |  |  |
| POST | `/api/v1/checkout` |  | checkout |
| GET | `/api/v1/track-order` |  | tracking |
| GET | `/api/v1/orders/{number}` |  |  |
| GET | `/api/v1/orders/{number}/invoice` |  |  |
| POST | `/api/v1/orders/{number}/payment-proof` |  |  |
| POST | `/api/v1/orders/{number}/pay` |  |  |
| POST | `/api/v1/orders/{number}/cancel` |  |  |
| POST | `/api/v1/orders/{number}/create-account` |  | auth |
| POST | `/api/v1/support/conversations` |  | chat |
| GET | `/api/v1/support/conversations/{token}` |  | chat |
| POST | `/api/v1/support/conversations/{token}/messages` |  | chat |
| GET | `/api/v1/orders` |  |  |
| GET | `/api/v1/support/conversations` |  |  |

## Admin (staff only)

| Method | Path | Permission | Rate limit |
|---|---|---|---|
| GET | `/api/v1/admin/notifications` |  |  |
| POST | `/api/v1/admin/notifications/read-all` |  |  |
| POST | `/api/v1/admin/notifications/{id}/read` |  |  |
| GET | `/api/v1/admin/products` | `products.view` |  |
| POST | `/api/v1/admin/products` | `products.create` |  |
| POST | `/api/v1/admin/products/generate-variants` | `products.create` |  |
| POST | `/api/v1/admin/products/bulk` | `products.update` |  |
| GET | `/api/v1/admin/products-export` | `products.export` |  |
| POST | `/api/v1/admin/products-import` | `products.import` |  |
| GET | `/api/v1/admin/products/{product}` | `products.view` |  |
| PUT | `/api/v1/admin/products/{product}` | `products.update` |  |
| DELETE | `/api/v1/admin/products/{product}` | `products.delete` |  |
| POST | `/api/v1/admin/products/{product}/images` | `products.update` |  |
| PUT | `/api/v1/admin/products/{product}/images/reorder` | `products.update` |  |
| PATCH | `/api/v1/admin/products/{product}/images/{image}` | `products.update` |  |
| DELETE | `/api/v1/admin/products/{product}/images/{image}` | `products.update` |  |
| GET | `/api/v1/admin/categories` | `categories.view` |  |
| POST | `/api/v1/admin/categories` | `categories.manage` |  |
| PUT | `/api/v1/admin/categories/{category}` | `categories.manage` |  |
| DELETE | `/api/v1/admin/categories/{category}` | `categories.manage` |  |
| GET | `/api/v1/admin/brands` | `categories.view` |  |
| POST | `/api/v1/admin/brands` | `categories.manage` |  |
| GET | `/api/v1/admin/collections` | `categories.view` |  |
| POST | `/api/v1/admin/collections` | `categories.manage` |  |
| DELETE | `/api/v1/admin/collections/{collection}` | `categories.manage` |  |
| GET | `/api/v1/admin/inventory` | `inventory.view` |  |
| POST | `/api/v1/admin/inventory/{variant}/adjust` | `inventory.adjust` |  |
| GET | `/api/v1/admin/inventory/{variant}/movements` | `inventory.view` |  |
| GET | `/api/v1/admin/orders` | `orders.view` |  |
| POST | `/api/v1/admin/orders` | `orders.create` |  |
| GET | `/api/v1/admin/orders/{order}` | `orders.view` |  |
| POST | `/api/v1/admin/orders/{order}/status` | `orders.update_status` |  |
| POST | `/api/v1/admin/orders/{order}/notes` | `orders.note` |  |
| POST | `/api/v1/admin/orders/{order}/refund` | `orders.refund` |  |
| POST | `/api/v1/admin/orders/{order}/shipments` | `shipping.fulfill` |  |
| PATCH | `/api/v1/admin/shipments/{shipment}` | `shipping.fulfill` |  |
| GET | `/api/v1/admin/payments` | `payments.view` |  |
| GET | `/api/v1/admin/payments/pending-transfers` | `payments.verify_transfer` |  |
| POST | `/api/v1/admin/payments/{payment}/approve` | `payments.verify_transfer` |  |
| POST | `/api/v1/admin/payments/{payment}/reject` | `payments.verify_transfer` |  |
| GET | `/api/v1/admin/payment-proofs/{proof}` | `payments.verify_transfer` |  |
| GET | `/api/v1/admin/payment-methods` | `payments.view` |  |
| POST | `/api/v1/admin/payment-methods` | `payments.manage_methods` |  |
| PUT | `/api/v1/admin/payment-methods/{method}` | `payments.manage_methods` |  |
| GET | `/api/v1/admin/bank-accounts` | `payments.manage_bank_accounts` |  |
| POST | `/api/v1/admin/bank-accounts` | `payments.manage_bank_accounts` |  |
| PUT | `/api/v1/admin/bank-accounts/{account}` | `payments.manage_bank_accounts` |  |
| DELETE | `/api/v1/admin/bank-accounts/{account}` | `payments.manage_bank_accounts` |  |
| GET | `/api/v1/admin/shipping/zones` | `shipping.view` |  |
| POST | `/api/v1/admin/shipping/zones` | `shipping.manage` |  |
| PUT | `/api/v1/admin/shipping/zones/{zone}` | `shipping.manage` |  |
| DELETE | `/api/v1/admin/shipping/zones/{zone}` | `shipping.manage` |  |
| POST | `/api/v1/admin/shipping/zones/{zone}/methods` | `shipping.manage` |  |
| PUT | `/api/v1/admin/shipping/methods/{method}` | `shipping.manage` |  |
| DELETE | `/api/v1/admin/shipping/methods/{method}` | `shipping.manage` |  |
| GET | `/api/v1/admin/discounts` | `discounts.view` |  |
| GET | `/api/v1/admin/discounts/{discount}` | `discounts.view` |  |
| POST | `/api/v1/admin/discounts` | `discounts.manage` |  |
| PUT | `/api/v1/admin/discounts/{discount}` | `discounts.manage` |  |
| DELETE | `/api/v1/admin/discounts/{discount}` | `discounts.manage` |  |
| GET | `/api/v1/admin/customers` | `customers.view` |  |
| GET | `/api/v1/admin/customers-export` | `customers.export` |  |
| GET | `/api/v1/admin/customers/{user}` | `customers.view` |  |
| PUT | `/api/v1/admin/customers/{user}` | `customers.update` |  |
| GET | `/api/v1/admin/permissions` | `roles.view` |  |
| GET | `/api/v1/admin/roles` | `roles.view` |  |
| GET | `/api/v1/admin/roles/{role}` | `roles.view` |  |
| POST | `/api/v1/admin/roles` | `roles.manage` |  |
| PUT | `/api/v1/admin/roles/{role}` | `roles.manage` |  |
| DELETE | `/api/v1/admin/roles/{role}` | `roles.manage` |  |
| GET | `/api/v1/admin/staff` | `staff.view` |  |
| POST | `/api/v1/admin/staff/invite` | `staff.invite` |  |
| PUT | `/api/v1/admin/staff/{user}` | `staff.manage` |  |
| GET | `/api/v1/admin/posts` | `content.view` |  |
| GET | `/api/v1/admin/posts/{post}` | `content.view` |  |
| POST | `/api/v1/admin/posts` | `content.manage` |  |
| PUT | `/api/v1/admin/posts/{post}` | `content.manage` |  |
| DELETE | `/api/v1/admin/posts/{post}` | `content.manage` |  |
| GET | `/api/v1/admin/posts/{post}/revisions` | `content.view` |  |
| POST | `/api/v1/admin/posts/{post}/revisions/{revision}/restore` | `content.manage` |  |
| GET | `/api/v1/admin/pages` | `content.view` |  |
| POST | `/api/v1/admin/pages` | `content.manage` |  |
| PUT | `/api/v1/admin/pages/{page}` | `content.manage` |  |
| DELETE | `/api/v1/admin/pages/{page}` | `content.manage` |  |
| GET | `/api/v1/admin/reviews` | `reviews.moderate` |  |
| POST | `/api/v1/admin/reviews/{review}/moderate` | `reviews.moderate` |  |
| GET | `/api/v1/admin/notification-templates` | `notifications.templates` |  |
| PUT | `/api/v1/admin/notification-templates/{key}` | `notifications.templates` |  |
| DELETE | `/api/v1/admin/notification-templates/{key}` | `notifications.templates` |  |
| GET | `/api/v1/admin/notification-logs` | `notifications.templates` |  |
| GET | `/api/v1/admin/support/conversations` | `support.view` |  |
| GET | `/api/v1/admin/support/conversations/{conversation}` | `support.view` |  |
| POST | `/api/v1/admin/support/conversations/{conversation}/reply` | `support.reply` |  |
| PUT | `/api/v1/admin/support/conversations/{conversation}` | `support.reply` |  |
| GET | `/api/v1/admin/analytics/definitions` |  |  |
| GET | `/api/v1/admin/analytics/overview` |  |  |
| GET | `/api/v1/admin/analytics/sales` |  |  |
| GET | `/api/v1/admin/analytics/sales/breakdown` |  |  |
| GET | `/api/v1/admin/analytics/products` |  |  |
| GET | `/api/v1/admin/analytics/customers` |  |  |
| GET | `/api/v1/admin/analytics/traffic` |  |  |
| GET | `/api/v1/admin/analytics/funnel` |  |  |
| GET | `/api/v1/admin/analytics/payments` |  |  |
| GET | `/api/v1/admin/analytics/shipping` |  |  |
| GET | `/api/v1/admin/analytics/support` |  |  |
| GET | `/api/v1/admin/analytics/marketing` |  |  |
| GET | `/api/v1/admin/analytics/customers/{user}/journey` | `customers.view` |  |
| GET | `/api/v1/admin/analytics/export/sales` | `analytics.export` |  |
| GET | `/api/v1/admin/settings` | `settings.view` |  |
| PUT | `/api/v1/admin/settings` | `settings.manage` |  |
| GET | `/api/v1/admin/currencies` | `settings.view` |  |
| POST | `/api/v1/admin/currencies` | `settings.manage` |  |
| GET | `/api/v1/admin/tax-rates` | `settings.view` |  |
| POST | `/api/v1/admin/tax-rates` | `settings.manage` |  |
| PUT | `/api/v1/admin/tax-rates/{rate}` | `settings.manage` |  |
| DELETE | `/api/v1/admin/tax-rates/{rate}` | `settings.manage` |  |
| GET | `/api/v1/admin/locations` | `settings.view` |  |
| POST | `/api/v1/admin/locations` | `settings.manage` |  |
| PUT | `/api/v1/admin/locations/{location}` | `settings.manage` |  |
| GET | `/api/v1/admin/audit-logs` | `audit.view` |  |
