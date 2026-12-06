<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Store;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public webhooks (own rate limit, no auth: authenticity = signature)
|--------------------------------------------------------------------------
*/
Route::post('webhooks/{provider}', [Store\WebhookController::class, 'handle'])->middleware('throttle:webhook');

Route::middleware('throttle:api')->group(function () {

    /* ------------------------------------------------------------ Auth */
    Route::prefix('auth')->group(function () {
        Route::middleware('throttle:auth')->group(function () {
            Route::post('register', [AuthController::class, 'register']);
            Route::post('login', [AuthController::class, 'login']);
            Route::post('google', [AuthController::class, 'google']);
            Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
            Route::post('reset-password', [AuthController::class, 'resetPassword']);
            Route::post('accept-invite', [AuthController::class, 'acceptInvite']);
        });
        Route::get('email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])->middleware('signed')->name('verification.verify');

        Route::middleware('auth:sanctum')->group(function () {
            Route::post('logout', [AuthController::class, 'logout']);
            Route::get('me', [AuthController::class, 'me']);
            Route::put('me', [AuthController::class, 'updateProfile']);
            Route::delete('me', [AuthController::class, 'deleteAccount']);
            Route::post('email/resend', [AuthController::class, 'resendVerification'])->middleware('throttle:auth');
            Route::put('password', [AuthController::class, 'changePassword']);
            Route::get('sessions', [AuthController::class, 'sessions']);
            Route::delete('sessions/{id}', [AuthController::class, 'revokeSession']);
            Route::middleware('staff')->group(function () {
                Route::post('2fa/enable', [AuthController::class, 'enableTwoFactor']);
                Route::post('2fa/confirm', [AuthController::class, 'confirmTwoFactor']);
                Route::delete('2fa', [AuthController::class, 'disableTwoFactor']);
            });
        });
    });

    /* ------------------------------------------------------------ Storefront (public / guest-friendly) */
    Route::get('store', [Store\StoreInfoController::class, 'show']);
    Route::get('categories', [Store\CatalogController::class, 'categories']);
    Route::get('collections', [Store\CatalogController::class, 'collections']);
    Route::get('collections/{slug}/products', [Store\CatalogController::class, 'collectionProducts']);
    Route::get('products', [Store\CatalogController::class, 'index'])->middleware('throttle:search');
    Route::get('products/featured', [Store\CatalogController::class, 'featured']);
    Route::get('products/suggest', [Store\CatalogController::class, 'suggest'])->middleware('throttle:search');
    Route::get('products/{slug}', [Store\CatalogController::class, 'show']);
    Route::get('products/{slug}/related', [Store\CatalogController::class, 'related']);
    Route::get('products/{slug}/reviews', [Store\CatalogController::class, 'reviews']);
    Route::post('products/{slug}/reviews', [Store\CatalogController::class, 'storeReview'])->middleware('auth:sanctum');
    Route::get('looks', [Store\LookController::class, 'index']);

    Route::get('blog', [Store\ContentController::class, 'posts']);
    Route::get('blog/{slug}', [Store\ContentController::class, 'post']);
    Route::get('pages/{slug}', [Store\ContentController::class, 'page']);
    Route::get('sitemap', [Store\ContentController::class, 'sitemap']);
    Route::get('feed', [Store\ContentController::class, 'rss']);

    Route::post('t', [Store\TrackingController::class, 'store'])->middleware('throttle:analytics');

    // Cart works for guests (X-Cart-Token) and signed-in users
    Route::prefix('cart')->group(function () {
        Route::get('/', [Store\CartController::class, 'show']);
        Route::put('/', [Store\CartController::class, 'updateCart']);
        Route::post('items/bulk', [Store\CartController::class, 'addMany']);
        Route::post('items', [Store\CartController::class, 'add']);
        Route::patch('items/{variantId}', [Store\CartController::class, 'update']);
        Route::delete('items/{variantId}', [Store\CartController::class, 'remove']);
        Route::post('coupon', [Store\CartController::class, 'applyCoupon'])->middleware('throttle:coupon');
        Route::delete('coupon', [Store\CartController::class, 'removeCoupon']);
    });

    Route::prefix('checkout')->group(function () {
        Route::post('shipping-rates', [Store\CheckoutController::class, 'shippingRates']);
        Route::get('payment-methods', [Store\CheckoutController::class, 'paymentMethods']);
        Route::post('/', [Store\CheckoutController::class, 'store'])->middleware('throttle:checkout');
    });

    // Orders: owner (signed in) OR holder of the secret order token
    Route::get('track-order', [Store\OrderController::class, 'track'])->middleware('throttle:tracking');
    Route::middleware('throttle:tracking')->group(function () {
        Route::get('orders/{number}', [Store\OrderController::class, 'show']);
        Route::get('orders/{number}/invoice', [Store\OrderController::class, 'invoice']);
        Route::post('orders/{number}/payment-proof', [Store\OrderController::class, 'uploadProof']);
        Route::post('orders/{number}/pay', [Store\OrderController::class, 'pay']);
        Route::post('orders/{number}/cancel', [Store\OrderController::class, 'cancel']);
        Route::post('orders/{number}/create-account', [Store\OrderController::class, 'createAccount'])->middleware('throttle:auth');
    });

    // Support chat (guests identified by conversation token)
    Route::post('support/conversations', [Store\SupportController::class, 'start'])->middleware('throttle:chat');
    Route::get('support/conversations/{token}', [Store\SupportController::class, 'show'])->middleware('throttle:chat');
    Route::post('support/conversations/{token}/messages', [Store\SupportController::class, 'send'])->middleware('throttle:chat');

    /* ------------------------------------------------------------ Signed-in customer */
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('orders', [Store\OrderController::class, 'index']);
        Route::get('support/conversations', [Store\SupportController::class, 'mine']);
        Route::apiResource('addresses', Store\AddressController::class)->except('show');
    });

    /* ------------------------------------------------------------ Admin (staff only, every route permission-gated) */
    Route::prefix('admin')->middleware(['auth:sanctum', 'staff'])->group(function () {
        $perm = fn (string ...$p) => 'permission:'.implode(',', $p);

        // dashboard bell (any staff)
        Route::get('notifications', [Admin\NotificationController::class, 'mine']);
        Route::post('notifications/read-all', [Admin\NotificationController::class, 'readAll']);
        Route::post('notifications/{id}/read', [Admin\NotificationController::class, 'read']);

        // catalog
        Route::get('products', [Admin\ProductController::class, 'index'])->middleware($perm('products.view'));
        Route::post('products', [Admin\ProductController::class, 'store'])->middleware($perm('products.create'));
        Route::post('products/generate-variants', [Admin\ProductController::class, 'generateVariants'])->middleware($perm('products.create'));
        Route::post('products/bulk', [Admin\ProductController::class, 'bulk'])->middleware($perm('products.update'));
        Route::get('products-export', [Admin\ProductImportExportController::class, 'export'])->middleware($perm('products.export'));
        Route::post('products-import', [Admin\ProductImportExportController::class, 'import'])->middleware($perm('products.import'));
        Route::get('products/{product}', [Admin\ProductController::class, 'show'])->middleware($perm('products.view'));
        Route::match(['put', 'patch'], 'products/{product}', [Admin\ProductController::class, 'update'])->middleware($perm('products.update'));
        Route::delete('products/{product}', [Admin\ProductController::class, 'destroy'])->middleware($perm('products.delete'));
        Route::post('products/{product}/images', [Admin\ProductImageController::class, 'store'])->middleware($perm('products.update'));
        Route::put('products/{product}/images/reorder', [Admin\ProductImageController::class, 'reorder'])->middleware($perm('products.update'));
        Route::patch('products/{product}/images/{image}', [Admin\ProductImageController::class, 'update'])->middleware($perm('products.update'));
        Route::delete('products/{product}/images/{image}', [Admin\ProductImageController::class, 'destroy'])->middleware($perm('products.update'));

        Route::get('looks', [Admin\LookController::class, 'index'])->middleware($perm('settings.view'));
        Route::put('looks-reorder', [Admin\LookController::class, 'reorder'])->middleware($perm('settings.manage'));
        Route::post('looks', [Admin\LookController::class, 'store'])->middleware($perm('settings.manage'));
        Route::get('looks/{look}', [Admin\LookController::class, 'show'])->middleware($perm('settings.view'));
        Route::put('looks/{look}', [Admin\LookController::class, 'update'])->middleware($perm('settings.manage'));
        Route::delete('looks/{look}', [Admin\LookController::class, 'destroy'])->middleware($perm('settings.manage'));
        Route::post('looks/{look}/image', [Admin\LookController::class, 'image'])->middleware($perm('settings.manage'));

        Route::get('categories', [Admin\CategoryController::class, 'index'])->middleware($perm('categories.view'));
        Route::post('categories', [Admin\CategoryController::class, 'store'])->middleware($perm('categories.manage'));
        Route::put('categories/{category}', [Admin\CategoryController::class, 'update'])->middleware($perm('categories.manage'));
        Route::delete('categories/{category}', [Admin\CategoryController::class, 'destroy'])->middleware($perm('categories.manage'));
        Route::get('brands', [Admin\CategoryController::class, 'brands'])->middleware($perm('categories.view'));
        Route::post('brands', [Admin\CategoryController::class, 'storeBrand'])->middleware($perm('categories.manage'));
        Route::get('collections', [Admin\CategoryController::class, 'collections'])->middleware($perm('categories.view'));
        Route::post('collections', [Admin\CategoryController::class, 'storeCollection'])->middleware($perm('categories.manage'));
        Route::delete('collections/{collection}', [Admin\CategoryController::class, 'destroyCollection'])->middleware($perm('categories.manage'));

        Route::get('inventory', [Admin\InventoryController::class, 'index'])->middleware($perm('inventory.view'));
        Route::post('inventory/{variant}/adjust', [Admin\InventoryController::class, 'adjust'])->middleware($perm('inventory.adjust'));
        Route::get('inventory/{variant}/movements', [Admin\InventoryController::class, 'movements'])->middleware($perm('inventory.view'));

        // orders & fulfilment
        Route::get('orders', [Admin\OrderController::class, 'index'])->middleware($perm('orders.view'));
        Route::post('orders', [Admin\OrderController::class, 'store'])->middleware($perm('orders.create'));
        Route::get('orders/{order}', [Admin\OrderController::class, 'show'])->middleware($perm('orders.view'));
        Route::post('orders/{order}/status', [Admin\OrderController::class, 'updateStatus'])->middleware($perm('orders.update_status'));
        Route::post('orders/{order}/notes', [Admin\OrderController::class, 'note'])->middleware($perm('orders.note'));
        Route::post('orders/{order}/refund', [Admin\OrderController::class, 'refund'])->middleware($perm('orders.refund'));
        Route::post('orders/{order}/shipments', [Admin\OrderController::class, 'createShipment'])->middleware($perm('shipping.fulfill'));
        Route::patch('shipments/{shipment}', [Admin\OrderController::class, 'updateShipment'])->middleware($perm('shipping.fulfill'));

        // payments
        Route::get('payments', [Admin\PaymentController::class, 'index'])->middleware($perm('payments.view'));
        Route::get('payments/pending-transfers', [Admin\PaymentController::class, 'pendingTransfers'])->middleware($perm('payments.verify_transfer'));
        Route::post('payments/{payment}/approve', [Admin\PaymentController::class, 'approve'])->middleware($perm('payments.verify_transfer'));
        Route::post('payments/{payment}/reject', [Admin\PaymentController::class, 'reject'])->middleware($perm('payments.verify_transfer'));
        Route::get('payment-proofs/{proof}', [Admin\PaymentController::class, 'proof'])->middleware($perm('payments.verify_transfer'));
        Route::get('payment-methods', [Admin\PaymentController::class, 'methods'])->middleware($perm('payments.view'));
        Route::post('payment-methods', [Admin\PaymentController::class, 'storeMethod'])->middleware($perm('payments.manage_methods'));
        Route::put('payment-methods/{method}', [Admin\PaymentController::class, 'updateMethod'])->middleware($perm('payments.manage_methods'));
        Route::get('bank-accounts', [Admin\PaymentController::class, 'bankAccounts'])->middleware($perm('payments.manage_bank_accounts'));
        Route::post('bank-accounts', [Admin\PaymentController::class, 'storeBankAccount'])->middleware($perm('payments.manage_bank_accounts'));
        Route::put('bank-accounts/{account}', [Admin\PaymentController::class, 'updateBankAccount'])->middleware($perm('payments.manage_bank_accounts'));
        Route::delete('bank-accounts/{account}', [Admin\PaymentController::class, 'destroyBankAccount'])->middleware($perm('payments.manage_bank_accounts'));

        // shipping
        Route::get('shipping/zones', [Admin\ShippingController::class, 'zones'])->middleware($perm('shipping.view'));
        Route::post('shipping/zones', [Admin\ShippingController::class, 'storeZone'])->middleware($perm('shipping.manage'));
        Route::put('shipping/zones/{zone}', [Admin\ShippingController::class, 'updateZone'])->middleware($perm('shipping.manage'));
        Route::delete('shipping/zones/{zone}', [Admin\ShippingController::class, 'destroyZone'])->middleware($perm('shipping.manage'));
        Route::post('shipping/zones/{zone}/methods', [Admin\ShippingController::class, 'storeMethod'])->middleware($perm('shipping.manage'));
        Route::put('shipping/methods/{method}', [Admin\ShippingController::class, 'updateMethod'])->middleware($perm('shipping.manage'));
        Route::delete('shipping/methods/{method}', [Admin\ShippingController::class, 'destroyMethod'])->middleware($perm('shipping.manage'));

        // discounts
        Route::get('discounts', [Admin\DiscountController::class, 'index'])->middleware($perm('discounts.view'));
        Route::get('discounts/{discount}', [Admin\DiscountController::class, 'show'])->middleware($perm('discounts.view'));
        Route::post('discounts', [Admin\DiscountController::class, 'store'])->middleware($perm('discounts.manage'));
        Route::put('discounts/{discount}', [Admin\DiscountController::class, 'update'])->middleware($perm('discounts.manage'));
        Route::delete('discounts/{discount}', [Admin\DiscountController::class, 'destroy'])->middleware($perm('discounts.manage'));

        // customers
        Route::get('customers', [Admin\CustomerController::class, 'index'])->middleware($perm('customers.view'));
        Route::get('customers-export', [Admin\CustomerController::class, 'export'])->middleware($perm('customers.export'));
        Route::get('customers/{user}', [Admin\CustomerController::class, 'show'])->middleware($perm('customers.view'));
        Route::put('customers/{user}', [Admin\CustomerController::class, 'update'])->middleware($perm('customers.update'));

        // roles, permissions, staff
        Route::get('permissions', [Admin\RoleController::class, 'permissions'])->middleware($perm('roles.view'));
        Route::get('roles', [Admin\RoleController::class, 'index'])->middleware($perm('roles.view'));
        Route::get('roles/{role}', [Admin\RoleController::class, 'show'])->middleware($perm('roles.view'));
        Route::post('roles', [Admin\RoleController::class, 'store'])->middleware($perm('roles.manage'));
        Route::put('roles/{role}', [Admin\RoleController::class, 'update'])->middleware($perm('roles.manage'));
        Route::delete('roles/{role}', [Admin\RoleController::class, 'destroy'])->middleware($perm('roles.manage'));
        Route::get('staff', [Admin\StaffController::class, 'index'])->middleware($perm('staff.view'));
        Route::post('staff/invite', [Admin\StaffController::class, 'invite'])->middleware($perm('staff.invite'));
        Route::put('staff/{user}', [Admin\StaffController::class, 'update'])->middleware($perm('staff.manage'));

        // content
        Route::get('posts', [Admin\ContentController::class, 'posts'])->middleware($perm('content.view'));
        Route::get('posts/{post}', [Admin\ContentController::class, 'showPost'])->middleware($perm('content.view'));
        Route::post('posts', [Admin\ContentController::class, 'storePost'])->middleware($perm('content.manage'));
        Route::put('posts/{post}', [Admin\ContentController::class, 'updatePost'])->middleware($perm('content.manage'));
        Route::delete('posts/{post}', [Admin\ContentController::class, 'destroyPost'])->middleware($perm('content.manage'));
        Route::get('posts/{post}/revisions', [Admin\ContentController::class, 'revisions'])->middleware($perm('content.view'));
        Route::post('posts/{post}/revisions/{revision}/restore', [Admin\ContentController::class, 'restoreRevision'])->middleware($perm('content.manage'));
        Route::get('pages', [Admin\ContentController::class, 'pages'])->middleware($perm('content.view'));
        Route::post('pages', [Admin\ContentController::class, 'savePage'])->middleware($perm('content.manage'));
        Route::put('pages/{page}', [Admin\ContentController::class, 'savePage'])->middleware($perm('content.manage'));
        Route::delete('pages/{page}', [Admin\ContentController::class, 'destroyPage'])->middleware($perm('content.manage'));
        Route::get('reviews', [Admin\ReviewController::class, 'index'])->middleware($perm('reviews.moderate'));
        Route::post('reviews/{review}/moderate', [Admin\ReviewController::class, 'moderate'])->middleware($perm('reviews.moderate'));

        // notifications templates
        Route::get('notification-templates', [Admin\NotificationController::class, 'templates'])->middleware($perm('notifications.templates'));
        Route::put('notification-templates/{key}', [Admin\NotificationController::class, 'saveTemplate'])->middleware($perm('notifications.templates'));
        Route::delete('notification-templates/{key}', [Admin\NotificationController::class, 'resetTemplate'])->middleware($perm('notifications.templates'));
        Route::get('notification-logs', [Admin\NotificationController::class, 'logs'])->middleware($perm('notifications.templates'));

        // support chat
        Route::get('support/conversations', [Admin\SupportController::class, 'index'])->middleware($perm('support.view'));
        Route::get('support/conversations/{conversation}', [Admin\SupportController::class, 'show'])->middleware($perm('support.view'));
        Route::post('support/conversations/{conversation}/reply', [Admin\SupportController::class, 'reply'])->middleware($perm('support.reply'));
        Route::put('support/conversations/{conversation}', [Admin\SupportController::class, 'update'])->middleware($perm('support.reply'));

        // analytics
        // Route::prefix('analytics')->middleware($perm('analytics.view'))->group(function () {
        Route::prefix('analytics')->middleware($perm('analytics.view'))->group(function () use ($perm) {
            Route::get('definitions', [Admin\AnalyticsController::class, 'definitions']);
            Route::get('overview', [Admin\AnalyticsController::class, 'overview']);
            Route::get('sales', [Admin\AnalyticsController::class, 'sales']);
            Route::get('sales/breakdown', [Admin\AnalyticsController::class, 'breakdown']);
            Route::get('products', [Admin\AnalyticsController::class, 'products']);
            Route::get('customers', [Admin\AnalyticsController::class, 'customers']);
            Route::get('traffic', [Admin\AnalyticsController::class, 'traffic']);
            Route::get('funnel', [Admin\AnalyticsController::class, 'funnel']);
            Route::get('payments', [Admin\AnalyticsController::class, 'payments']);
            Route::get('shipping', [Admin\AnalyticsController::class, 'shipping']);
            Route::get('support', [Admin\AnalyticsController::class, 'support']);
            Route::get('marketing', [Admin\AnalyticsController::class, 'marketing']);
            Route::get('customers/{user}/journey', [Admin\AnalyticsController::class, 'journey'])->middleware($perm('customers.view'));
            Route::get('export/sales', [Admin\AnalyticsController::class, 'exportSales'])->middleware($perm('analytics.export'));
        });

        // settings
        Route::get('settings', [Admin\SettingsController::class, 'index'])->middleware($perm('settings.view'));
        Route::put('settings', [Admin\SettingsController::class, 'update'])->middleware($perm('settings.manage'));
        Route::get('currencies', [Admin\SettingsController::class, 'currencies'])->middleware($perm('settings.view'));
        Route::post('currencies', [Admin\SettingsController::class, 'saveCurrency'])->middleware($perm('settings.manage'));
        Route::get('tax-rates', [Admin\SettingsController::class, 'taxRates'])->middleware($perm('settings.view'));
        Route::post('tax-rates', [Admin\SettingsController::class, 'saveTaxRate'])->middleware($perm('settings.manage'));
        Route::put('tax-rates/{rate}', [Admin\SettingsController::class, 'saveTaxRate'])->middleware($perm('settings.manage'));
        Route::delete('tax-rates/{rate}', [Admin\SettingsController::class, 'destroyTaxRate'])->middleware($perm('settings.manage'));
        Route::get('locations', [Admin\SettingsController::class, 'locations'])->middleware($perm('settings.view'));
        Route::post('locations', [Admin\SettingsController::class, 'saveLocation'])->middleware($perm('settings.manage'));
        Route::put('locations/{location}', [Admin\SettingsController::class, 'saveLocation'])->middleware($perm('settings.manage'));

        Route::get('audit-logs', [Admin\AuditLogController::class, 'index'])->middleware($perm('audit.view'));
    });
});
