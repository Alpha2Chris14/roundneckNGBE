<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $t) {
            $t->char('code', 3)->primary();
            $t->string('name');
            $t->string('symbol', 8);
            $t->unsignedTinyInteger('decimals')->default(2);
            $t->boolean('is_enabled')->default(true);
            $t->decimal('rate', 18, 8)->default(1);   // 1 unit of base currency = rate units of this currency
            $t->timestamp('rate_updated_at')->nullable();
            $t->timestamps();
        });

        Schema::create('tax_rates', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->char('country', 2)->nullable();       // null = any
            $t->string('region')->nullable();
            $t->string('tax_class', 32)->default('standard');
            $t->unsignedInteger('rate_bps');          // 750 = 7.5%
            $t->boolean('applies_to_shipping')->default(false);
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('priority')->default(0);
            $t->timestamps();
        });

        Schema::create('carts', function (Blueprint $t) {
            $t->id();
            $t->string('token', 40)->unique();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('email')->nullable();
            $t->char('currency', 3);
            $t->string('discount_code')->nullable();
            $t->string('note', 1000)->nullable();
            $t->timestamp('last_activity_at')->nullable()->index();
            $t->timestamp('abandoned_notified_at')->nullable();
            $t->unsignedBigInteger('converted_order_id')->nullable();
            $t->timestamps();
        });

        Schema::create('cart_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('cart_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_variant_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('quantity');
            $t->timestamps();
            $t->unique(['cart_id', 'product_variant_id']);
        });

        Schema::create('discounts', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('code')->nullable()->unique();
            $t->string('type', 24);        // percentage|fixed|free_shipping|buy_x_get_y
            $t->unsignedBigInteger('value')->default(0);   // percentage: basis points (1000=10%), fixed: minor units
            $t->char('currency', 3)->nullable();           // for fixed
            $t->boolean('is_automatic')->default(false);
            $t->unsignedBigInteger('min_subtotal')->nullable();
            $t->unsignedInteger('min_quantity')->nullable();
            $t->json('applies_to')->nullable();            // {product_ids:[], category_ids:[]}
            $t->unsignedInteger('buy_quantity')->nullable();
            $t->unsignedInteger('get_quantity')->nullable();
            $t->unsignedInteger('get_percent_bps')->nullable();
            $t->json('tiers')->nullable();                 // [{min_quantity, value}] for percentage
            $t->json('countries')->nullable();
            $t->boolean('first_order_only')->default(false);
            $t->boolean('applies_to_sale_items')->default(true);
            $t->boolean('combinable')->default(false);
            $t->unsignedSmallInteger('priority')->default(0);
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->unsignedInteger('usage_limit')->nullable();
            $t->unsignedInteger('per_customer_limit')->nullable();
            $t->unsignedInteger('used_count')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->string('number', 32)->unique();
            $t->string('public_token', 40)->unique();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('email')->index();
            $t->string('phone', 32)->nullable();
            $t->string('status', 24)->default('pending')->index();
            $t->string('payment_status', 24)->default('unpaid')->index();
            $t->string('fulfillment_status', 24)->default('unfulfilled')->index();
            $t->char('currency', 3);
            $t->decimal('exchange_rate', 18, 8)->default(1);
            $t->unsignedBigInteger('subtotal');
            $t->unsignedBigInteger('discount_total')->default(0);
            $t->unsignedBigInteger('shipping_total')->default(0);
            $t->unsignedBigInteger('tax_total')->default(0);
            $t->unsignedBigInteger('total');
            $t->unsignedBigInteger('amount_paid')->default(0);
            $t->unsignedBigInteger('amount_refunded')->default(0);
            $t->json('shipping_address');
            $t->json('billing_address')->nullable();
            $t->json('shipping_method')->nullable();
            $t->json('discount_snapshot')->nullable();
            $t->string('customer_note', 1000)->nullable();
            $t->string('payment_method_code', 32)->nullable();
            $t->string('cancel_reason')->nullable();
            $t->string('source', 64)->nullable();
            $t->string('session_id', 64)->nullable();
            $t->timestamp('reserved_until')->nullable()->index();
            $t->timestamp('placed_at')->nullable()->index();
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('shipped_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('order_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('product_id')->nullable();
            // snapshots so later edits never rewrite history
            $t->string('name');
            $t->string('variant_title')->nullable();
            $t->string('sku');
            $t->json('options')->nullable();
            $t->string('image_url')->nullable();
            $t->unsignedBigInteger('unit_price');
            $t->unsignedBigInteger('unit_cost')->nullable();
            $t->unsignedInteger('quantity');
            $t->unsignedBigInteger('discount_total')->default(0);
            $t->unsignedBigInteger('tax_total')->default(0);
            $t->unsignedBigInteger('total');
            $t->unsignedInteger('fulfilled_quantity')->default(0);
            $t->unsignedInteger('refunded_quantity')->default(0);
            $t->timestamps();
        });

        Schema::create('order_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('type', 32);              // status|payment|fulfillment|note|system
            $t->string('from_status', 32)->nullable();
            $t->string('to_status', 32)->nullable();
            $t->text('note')->nullable();
            $t->boolean('visible_to_customer')->default(false);
            $t->json('meta')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('discount_redemptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('discount_id')->constrained()->cascadeOnDelete();
            $t->foreignId('order_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('email');
            $t->unsignedBigInteger('amount');
            $t->timestamps();
            $t->unique(['discount_id', 'order_id']);
        });
    }

    public function down(): void
    {
        foreach (['discount_redemptions', 'order_events', 'order_items', 'orders', 'discounts', 'cart_items', 'carts', 'tax_rates', 'currencies'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
