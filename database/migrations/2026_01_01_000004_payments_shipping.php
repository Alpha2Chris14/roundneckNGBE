<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $t) {
            $t->id();
            $t->string('code', 32)->unique();           // maps to config('shop.payment_gateways')
            $t->string('name');
            $t->string('display_name');
            $t->text('instructions')->nullable();
            $t->json('currencies')->nullable();         // null = any
            $t->json('countries')->nullable();          // null = any
            $t->unsignedBigInteger('min_amount')->nullable();
            $t->unsignedBigInteger('max_amount')->nullable();
            $t->unsignedInteger('fee_percent_bps')->default(0);
            $t->unsignedBigInteger('fee_fixed')->default(0);
            $t->json('config')->nullable();            // non-secret options only
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
        });

        Schema::create('bank_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('bank_name');
            $t->string('account_name');
            $t->text('account_number');                 // encrypted cast
            $t->char('currency', 3);
            $t->char('country', 2)->nullable();
            $t->text('instructions')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained()->cascadeOnDelete();
            $t->string('method_code', 32);
            $t->string('reference')->unique();
            $t->string('status', 24)->default('initiated')->index();  // initiated|pending|pending_verification|paid|failed|abandoned|rejected
            $t->unsignedBigInteger('amount');
            $t->unsignedBigInteger('amount_received')->nullable();
            $t->char('currency', 3);
            $t->unsignedBigInteger('fee')->default(0);
            $t->foreignId('bank_account_id')->nullable()->constrained()->nullOnDelete();
            $t->text('authorization_url')->nullable();
            $t->string('provider_reference')->nullable()->index();
            $t->json('provider_response')->nullable();
            $t->string('rejected_reason')->nullable();
            $t->unsignedBigInteger('verified_by')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });

        Schema::create('payment_proofs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $t->string('path');
            $t->string('original_name')->nullable();
            $t->string('sender_name')->nullable();
            $t->unsignedBigInteger('amount')->nullable();
            $t->date('paid_on')->nullable();
            $t->string('note', 500)->nullable();
            $t->timestamps();
        });

        Schema::create('refunds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained()->cascadeOnDelete();
            $t->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('amount');
            $t->string('reason')->nullable();
            $t->string('status', 16)->default('pending');  // pending|processed|failed|manual
            $t->string('provider_reference')->nullable();
            $t->json('items')->nullable();                  // [{order_item_id, quantity}]
            $t->boolean('restock')->default(false);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });

        Schema::create('webhook_events', function (Blueprint $t) {
            $t->id();
            $t->string('provider', 32);
            $t->string('event_id');
            $t->string('event_type')->nullable();
            $t->json('payload');
            $t->boolean('signature_valid')->default(false);
            $t->timestamp('processed_at')->nullable();
            $t->text('error')->nullable();
            $t->timestamps();
            $t->unique(['provider', 'event_id']);
        });

        Schema::create('shipping_zones', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->json('countries')->nullable();    // ISO-2 list; ["*"] = rest of world
            $t->json('regions')->nullable();
            $t->json('postcodes')->nullable();    // patterns, e.g. "100*"
            $t->unsignedSmallInteger('priority')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('shipping_methods', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shipping_zone_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('type', 16);              // flat|per_item|weight|subtotal|free|pickup
            $t->json('config')->nullable();      // flat:{amount} per_item:{amount} weight:{brackets:[{up_to_grams,amount}]} subtotal:{brackets:[{up_to,amount}]}
            $t->unsignedBigInteger('free_over')->nullable();
            $t->unsignedBigInteger('handling_fee')->default(0);
            $t->char('currency', 3);
            $t->unsignedSmallInteger('eta_min_days')->nullable();
            $t->unsignedSmallInteger('eta_max_days')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
        });

        Schema::create('shipments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained()->cascadeOnDelete();
            $t->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $t->string('provider', 32)->nullable();
            $t->string('carrier')->nullable();
            $t->string('service')->nullable();
            $t->string('tracking_number')->nullable()->index();
            $t->string('tracking_url')->nullable();
            $t->string('label_url')->nullable();
            $t->string('status', 24)->default('pending');   // pending|shipped|in_transit|out_for_delivery|delivered|exception
            $t->unsignedBigInteger('cost')->default(0);
            $t->date('estimated_delivery')->nullable();
            $t->timestamp('shipped_at')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamps();
        });

        Schema::create('shipment_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shipment_id')->constrained()->cascadeOnDelete();
            $t->foreignId('order_item_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('quantity');
        });
    }

    public function down(): void
    {
        foreach (['shipment_items', 'shipments', 'shipping_methods', 'shipping_zones', 'webhook_events', 'refunds', 'payment_proofs', 'payments', 'bank_accounts', 'payment_methods'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
