<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('phone', 32)->nullable()->after('email');
            $t->string('type', 16)->default('customer')->index();   // customer | staff
            $t->string('status', 16)->default('active');            // active | suspended
            $t->string('google_id')->nullable()->unique();
            $t->string('avatar_url')->nullable();
            $t->string('locale', 8)->default('en');
            $t->boolean('marketing_opt_in')->default(false);
            $t->text('two_factor_secret')->nullable();
            $t->timestamp('two_factor_confirmed_at')->nullable();
            $t->unsignedSmallInteger('failed_logins')->default(0);
            $t->timestamp('locked_until')->nullable();
            $t->timestamp('last_login_at')->nullable();
            $t->boolean('must_change_password')->default(false);
            $t->softDeletes();
        });

        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug')->unique();
            $t->string('description')->nullable();
            $t->boolean('is_protected')->default(false);
            $t->timestamps();
        });

        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();   // resource.action
            $t->string('module')->index();
            $t->timestamps();
        });

        Schema::create('permission_role', function (Blueprint $t) {
            $t->foreignId('role_id')->constrained()->cascadeOnDelete();
            $t->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $t->primary(['role_id', 'permission_id']);
        });

        Schema::create('role_user', function (Blueprint $t) {
            $t->id();
            $t->foreignId('role_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Reserved for scoped permissions (e.g. one warehouse). Not enforced yet.
            $t->string('scope_type')->nullable();
            $t->unsignedBigInteger('scope_id')->nullable();
            $t->unique(['role_id', 'user_id', 'scope_type', 'scope_id'], 'role_user_unique');
        });

        Schema::create('staff_invitations', function (Blueprint $t) {
            $t->id();
            $t->string('email')->index();
            $t->string('name')->nullable();
            $t->string('token_hash', 64)->unique();
            $t->json('role_ids');
            $t->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('expires_at');
            $t->timestamp('accepted_at')->nullable();
            $t->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('actor_id')->nullable()->index();
            $t->string('action')->index();
            $t->string('subject_type')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->json('meta')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('settings', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->json('value')->nullable();
            $t->boolean('is_secret')->default(false);
            $t->timestamps();
        });

        Schema::create('addresses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('label')->nullable();
            $t->string('first_name');
            $t->string('last_name');
            $t->string('phone', 32)->nullable();
            $t->string('line1');
            $t->string('line2')->nullable();
            $t->string('city');
            $t->string('region')->nullable();
            $t->string('postal_code', 20)->nullable();
            $t->char('country', 2);
            $t->boolean('is_default_shipping')->default(false);
            $t->boolean('is_default_billing')->default(false);
            $t->timestamps();
        });

        Schema::create('notifications', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('type');
            $t->morphs('notifiable');
            $t->text('data');
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['notifications', 'addresses', 'settings', 'audit_logs', 'staff_invitations', 'role_user', 'permission_role', 'permissions', 'roles'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
