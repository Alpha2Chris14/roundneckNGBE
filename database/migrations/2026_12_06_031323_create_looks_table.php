<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('looks', function (Blueprint $table) {
            $table->id();
            $table->string('title', 120);
            $table->string('slug')->unique();
            $table->string('image_url')->nullable();
            $table->string('image_path')->nullable();
            $table->string('instagram_handle', 100)->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['is_active', 'position']);
        });

        Schema::create('look_pins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('look_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_variant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('label', 60)->nullable();
            $table->decimal('x', 5, 2);
            $table->decimal('y', 5, 2);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->index(['look_id', 'position']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('look_pins');
        Schema::dropIfExists('looks');
    }
};
