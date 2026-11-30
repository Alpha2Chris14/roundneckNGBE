<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('posts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('title');
            $t->string('slug')->unique();
            $t->string('excerpt', 500)->nullable();
            $t->longText('body');
            $t->string('cover_url')->nullable();
            $t->string('category')->nullable()->index();
            $t->json('tags')->nullable();
            $t->json('related_product_ids')->nullable();
            $t->string('status', 16)->default('draft')->index();   // draft|scheduled|published
            $t->timestamp('published_at')->nullable()->index();
            $t->string('preview_token', 40)->nullable();
            $t->string('meta_title')->nullable();
            $t->string('meta_description', 320)->nullable();
            $t->string('canonical_url')->nullable();
            $t->string('og_image_url')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('post_revisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('post_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->longText('body');
            $t->unsignedBigInteger('edited_by')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('pages', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->string('slug')->unique();
            $t->longText('body');
            $t->string('status', 16)->default('draft');
            $t->string('meta_title')->nullable();
            $t->string('meta_description', 320)->nullable();
            $t->timestamps();
        });

        Schema::create('notification_templates', function (Blueprint $t) {
            $t->id();
            $t->string('key', 64);
            $t->string('channel', 16)->default('mail');
            $t->string('subject');
            $t->text('body');
            $t->boolean('is_transactional')->default(true);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['key', 'channel']);
        });

        Schema::create('notification_logs', function (Blueprint $t) {
            $t->id();
            $t->string('template_key', 64)->index();
            $t->string('channel', 16);
            $t->string('recipient');
            $t->string('subject')->nullable();
            $t->string('status', 16)->default('queued');
            $t->text('error')->nullable();
            $t->timestamps();
        });

        Schema::create('conversations', function (Blueprint $t) {
            $t->id();
            $t->string('token', 40)->unique();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('email');
            $t->string('name')->nullable();
            $t->string('subject')->nullable();
            $t->string('status', 16)->default('open')->index();    // open|waiting|resolved
            $t->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('last_message_at')->nullable();
            $t->timestamp('first_response_at')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
        });

        Schema::create('messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $t->string('sender_type', 16);                        // customer|staff|note (internal)
            $t->unsignedBigInteger('sender_id')->nullable();
            $t->text('body');
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });

        Schema::create('reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedTinyInteger('rating');
            $t->string('title')->nullable();
            $t->text('body')->nullable();
            $t->string('status', 16)->default('pending')->index();
            $t->timestamps();
            $t->unique(['product_id', 'user_id']);
        });

        Schema::create('visits', function (Blueprint $t) {
            $t->id();
            $t->string('session_id', 64)->unique();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('source', 100)->nullable()->index();   // utm_source or referrer host or "direct"
            $t->string('medium', 100)->nullable();
            $t->string('campaign', 150)->nullable();
            $t->string('referrer', 500)->nullable();
            $t->string('landing_path', 500)->nullable();
            $t->string('device', 16)->nullable();             // desktop|mobile|tablet
            $t->char('country', 2)->nullable();
            $t->timestamp('started_at')->useCurrent()->index();
        });

        Schema::create('events', function (Blueprint $t) {
            $t->id();
            $t->string('session_id', 64)->index();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('type', 32)->index();   // page_view|product_view|add_to_cart|checkout_start|payment_submitted|purchase|search
            $t->string('path', 500)->nullable();
            $t->unsignedBigInteger('product_id')->nullable()->index();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->json('meta')->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        foreach (['events', 'visits', 'reviews', 'messages', 'conversations', 'notification_logs', 'notification_templates', 'pages', 'post_revisions', 'posts'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
