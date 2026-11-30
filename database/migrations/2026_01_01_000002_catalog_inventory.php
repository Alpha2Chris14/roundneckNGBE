<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('parent_id')->nullable()->constrained('categories')->nullOnDelete();
            $t->string('name');
            $t->string('slug')->unique();
            $t->text('description')->nullable();
            $t->string('image_url')->nullable();
            $t->unsignedInteger('position')->default(0);
            $t->boolean('is_active')->default(true);
            $t->string('meta_title')->nullable();
            $t->string('meta_description')->nullable();
            $t->timestamps();
        });

        Schema::create('brands', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug')->unique();
            $t->timestamps();
        });

        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug')->unique();
            $t->string('sku')->nullable()->unique();           // product-level grouping code
            $t->string('short_description', 500)->nullable();
            $t->longText('description')->nullable();
            $t->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status', 16)->default('draft')->index(); // draft|active|archived
            $t->boolean('is_featured')->default(false)->index();
            $t->unsignedInteger('featured_position')->default(0);
            $t->char('currency', 3);
            $t->unsignedBigInteger('base_price');              // minor units
            $t->unsignedBigInteger('sale_price')->nullable();
            $t->timestamp('sale_starts_at')->nullable();
            $t->timestamp('sale_ends_at')->nullable();
            $t->unsignedBigInteger('cost_price')->nullable();  // admin-only
            $t->unsignedInteger('weight_grams')->nullable();
            $t->unsignedInteger('length_mm')->nullable();
            $t->unsignedInteger('width_mm')->nullable();
            $t->unsignedInteger('height_mm')->nullable();
            $t->string('tax_class', 32)->default('standard');
            $t->boolean('requires_shipping')->default(true);
            $t->json('tags')->nullable();
            // stock rules
            $t->boolean('track_stock')->default(true);
            $t->boolean('allow_backorder')->default(false);
            $t->unsignedInteger('low_stock_threshold')->default(5);
            $t->unsignedInteger('min_per_order')->default(1);
            $t->unsignedInteger('max_per_order')->nullable();
            // SEO
            $t->string('meta_title')->nullable();
            $t->string('meta_description', 320)->nullable();
            $t->string('canonical_url')->nullable();
            $t->string('og_image_url')->nullable();
            $t->decimal('rating_avg', 3, 2)->default(0);
            $t->unsignedInteger('rating_count')->default(0);
            $t->unsignedInteger('sold_count')->default(0);
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('category_product', function (Blueprint $t) {
            $t->foreignId('category_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->primary(['category_id', 'product_id']);
        });

        Schema::create('collections', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug')->unique();
            $t->string('type', 16)->default('manual');   // manual | rule
            $t->json('rules')->nullable();               // {tags:[], category_ids:[], max_price:, min_price:, on_sale:}
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('collection_product', function (Blueprint $t) {
            $t->foreignId('collection_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->primary(['collection_id', 'product_id']);
        });

        Schema::create('product_options', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->unsignedSmallInteger('position')->default(0);
            $t->unique(['product_id', 'name']);
        });

        Schema::create('product_option_values', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_option_id')->constrained()->cascadeOnDelete();
            $t->string('value');
            $t->string('swatch')->nullable();   // hex colour or image url
            $t->unsignedSmallInteger('position')->default(0);
            $t->unique(['product_option_id', 'value']);
        });

        Schema::create('product_variants', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->string('sku')->unique();
            $t->string('title');
            $t->string('options_key', 191);                     // sorted option-value ids, or "default"
            $t->unsignedBigInteger('price')->nullable();        // null => product base_price
            $t->unsignedBigInteger('sale_price')->nullable();
            $t->unsignedBigInteger('cost_price')->nullable();
            $t->string('barcode')->nullable();
            $t->unsignedInteger('weight_grams')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('is_default')->default(false);
            $t->unsignedSmallInteger('position')->default(0);
            $t->softDeletes();
            $t->timestamps();
            $t->unique(['product_id', 'options_key']);
        });

        Schema::create('variant_option_value', function (Blueprint $t) {
            $t->foreignId('product_variant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_option_value_id')->constrained('product_option_values')->cascadeOnDelete();
            $t->primary(['product_variant_id', 'product_option_value_id']);
        });

        Schema::create('variant_prices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_variant_id')->constrained()->cascadeOnDelete();
            $t->char('currency', 3);
            $t->unsignedBigInteger('price');
            $t->unsignedBigInteger('sale_price')->nullable();
            $t->unique(['product_variant_id', 'currency']);
        });

        Schema::create('product_images', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $t->string('path');
            $t->string('url');
            $t->string('alt')->nullable();
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
        });

        Schema::create('slug_redirects', function (Blueprint $t) {
            $t->id();
            $t->string('old_slug')->unique();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->timestamps();
        });

        Schema::create('locations', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('code')->unique();
            $t->boolean('is_default')->default(false);
            $t->json('address')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('inventory_levels', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_variant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('location_id')->constrained()->cascadeOnDelete();
            $t->integer('on_hand')->default(0);
            $t->integer('reserved')->default(0);
            $t->timestamps();
            $t->unique(['product_variant_id', 'location_id']);
        });

        Schema::create('inventory_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_variant_id')->constrained()->cascadeOnDelete();
            $t->foreignId('location_id')->constrained()->cascadeOnDelete();
            $t->string('type', 24);           // sale|restock|adjustment|return|correction|initial
            $t->integer('quantity');          // signed change of on_hand
            $t->integer('balance_after');
            $t->string('reason')->nullable();
            $t->string('reference_type')->nullable();
            $t->unsignedBigInteger('reference_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['product_variant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['inventory_movements', 'inventory_levels', 'locations', 'slug_redirects', 'product_images', 'variant_prices', 'variant_option_value', 'product_variants', 'product_option_values', 'product_options', 'collection_product', 'collections', 'category_product', 'products', 'brands', 'categories'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
