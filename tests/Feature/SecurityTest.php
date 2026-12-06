<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use BuildsShop, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedShop();
    }

    public function test_security_headers_are_present(): void
    {
        $r = $this->getJson('/api/v1/store')->assertOk();
        $r->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy');
        $this->assertStringContainsString("default-src 'none'", $r->headers->get('Content-Security-Policy'));
    }

    public function test_errors_are_json_and_do_not_leak_internals(): void
    {
        $r = $this->get('/api/v1/does-not-exist', ['Accept' => 'text/html'])->assertStatus(404);
        $this->assertStringStartsWith('application/json', $r->headers->get('Content-Type'));
        $this->assertStringNotContainsString('vendor/', $r->getContent());
    }

    public function test_search_input_is_treated_as_data_not_sql(): void
    {
        $this->product(['name' => 'Normal Tee'], 5);
        foreach (["' OR 1=1 --", '"; DROP TABLE products; --', '%', '_', '\\', 'a%b_c', "Robert'); DROP TABLE users;--"] as $q) {
            $res = $this->getJson('/api/v1/products?q='.urlencode($q))->assertOk();
            $this->assertCount(0, $res->json('data'), "Query [$q] must not match everything");
        }
        $this->assertDatabaseCount('products', 1);
        $this->getJson('/api/v1/products?sort='.urlencode('id; DROP TABLE x'))->assertStatus(422);
        $this->getJson('/api/v1/products?category='.urlencode("x' OR '1'='1"))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_rich_text_is_sanitised_against_xss(): void
    {
        $this->actingAsUser($this->owner());
        $evil = '<p onclick="steal()">Hello</p><script>alert(1)</script><img src=x onerror=alert(2)><a href="javascript:alert(3)">x</a><iframe src="https://evil.test"></iframe>';
        $id = $this->postJson('/api/v1/admin/products', ['name' => 'Xss', 'currency' => 'NGN', 'base_price' => 100, 'status' => 'active', 'description' => $evil, 'variants' => [['sku' => 'XSS-1']]])->assertCreated()->json('data.id');
        $stored = Product::find($id)->description;
        foreach (['<script', 'onclick', 'onerror', 'javascript:', '<iframe'] as $bad) {
            $this->assertStringNotContainsString($bad, $stored);
        }
        $this->assertStringContainsString('Hello', $stored);

        $post = $this->postJson('/api/v1/admin/posts', ['title' => 'T', 'body' => '<script>alert(1)</script><p>ok</p>'])->assertCreated()->json('data');
        $this->assertStringNotContainsString('<script', $post['body']);
    }

    public function test_object_level_access_on_addresses(): void
    {
        $alice = $this->customer('alice@example.com');
        $addr = $alice->addresses()->create($this->address() + ['country' => 'NG']);
        $this->actingAsUser($this->customer('bob@example.com'));
        $this->putJson("/api/v1/addresses/{$addr->id}", ['city' => 'Hacked'])->assertStatus(404);
        $this->deleteJson("/api/v1/addresses/{$addr->id}")->assertStatus(404);
        $this->getJson('/api/v1/addresses')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame('Lagos', $addr->fresh()->city);
    }

    public function test_profile_update_ignores_privileged_fields(): void
    {
        $u = $this->customer('p@example.com');
        $this->actingAsUser($u)->putJson('/api/v1/auth/me', ['name' => 'New Name', 'type' => 'staff', 'status' => 'active', 'google_id' => 'x', 'email_verified_at' => now()->toDateTimeString()])->assertOk();
        $u->refresh();
        $this->assertSame('New Name', $u->name);
        $this->assertSame('customer', $u->type);
        $this->assertNull($u->google_id);
        $this->assertNull($u->email_verified_at);
    }

    public function test_customers_cannot_see_staff_data_or_hit_admin_with_their_token(): void
    {
        $this->owner();
        $this->actingAsUser($this->customer('c@example.com'));
        foreach (['/api/v1/admin/staff', '/api/v1/admin/customers', '/api/v1/admin/audit-logs', '/api/v1/admin/settings', '/api/v1/admin/analytics/overview'] as $url) {
            $this->getJson($url)->assertStatus(403);
        }
    }

    public function test_suspended_staff_lose_access_immediately(): void
    {
        $u = $this->staff(['orders.view']);
        $this->actingAsUser($u)->getJson('/api/v1/admin/orders')->assertOk();
        $u->forceFill(['status' => 'suspended'])->save();
        $this->getJson('/api/v1/admin/orders')->assertStatus(403);
    }

    public function test_settings_only_accept_whitelisted_keys(): void
    {
        $admin = $this->staff(['settings.manage', 'settings.view']);
        $this->actingAsUser($admin)->putJson('/api/v1/admin/settings', ['settings' => [
            'support_email' => 'help@shop.test',
            'ceo_name' => 'Roundneckng CEO',
            'ceo_bio' => 'Everyday essentials, made for everybody.',
            'homepage_videos' => ['https://www.instagram.com/reel/C0ffee_12/'],
        ]])->assertOk();
        $this->assertSame('help@shop.test', Setting::get('support_email'));
        $this->assertSame(['https://www.instagram.com/reel/C0ffee_12/'], Setting::get('homepage_videos'));
        $this->putJson('/api/v1/admin/settings', ['settings' => ['app_key' => 'x']])->assertStatus(422);
        $this->putJson('/api/v1/admin/settings', ['settings' => ['paystack_secret' => 'x']])->assertStatus(422);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/store')->assertOk()
            ->assertJsonPath('data.settings.support_email', 'help@shop.test')
            ->assertJsonPath('data.settings.ceo_name', 'Roundneckng CEO')
            ->assertJsonPath('data.settings.homepage_videos.0', 'https://www.instagram.com/reel/C0ffee_12/');
    }

    public function test_homepage_video_settings_require_secure_urls(): void
    {
        $admin = $this->staff(['settings.manage']);

        $this->actingAsUser($admin)->putJson('/api/v1/admin/settings', [
            'settings' => ['homepage_videos' => ['http://www.youtube.com/watch?v=abc123']],
        ])->assertStatus(422);

        $this->assertNull(Setting::get('homepage_videos'));
    }

    public function test_audit_log_is_append_only(): void
    {
        $log = AuditLog::record('test.action');
        $this->expectException(\LogicException::class);
        $log->update(['action' => 'tampered']);
    }

    public function test_audit_log_cannot_be_deleted(): void
    {
        $log = AuditLog::record('test.action');
        $this->expectException(\LogicException::class);
        $log->delete();
    }

    public function test_sensitive_actions_are_audited_with_the_actor(): void
    {
        $owner = $this->owner();
        $this->actingAsUser($owner)->postJson('/api/v1/admin/roles', ['name' => 'Temp', 'permissions' => ['orders.view']])->assertCreated();
        $this->assertDatabaseHas('audit_logs', ['action' => 'role.created', 'actor_id' => $owner->id]);
        $this->getJson('/api/v1/admin/audit-logs')->assertOk()->assertJsonPath('data.data.0.action', 'role.created');
        $this->actingAsUser($this->staff(['orders.view'], 'nolog@example.com'))->getJson('/api/v1/admin/audit-logs')->assertStatus(403);
    }

    public function test_unknown_webhook_provider_is_404_and_get_is_not_allowed(): void
    {
        $this->postJson('/api/v1/webhooks/nonexistent', [])->assertStatus(404);
        $this->getJson('/api/v1/webhooks/paystack')->assertStatus(405);
    }

    public function test_invalid_json_and_oversized_values_are_rejected_cleanly(): void
    {
        $this->actingAsUser($this->customer('big@example.com'));
        $this->postJson('/api/v1/support/conversations', ['message' => str_repeat('x', 5000)])->assertStatus(422);
        $this->postJson('/api/v1/addresses', ['first_name' => str_repeat('a', 500), 'last_name' => 'x', 'line1' => 'x', 'city' => 'x', 'country' => 'NG'])->assertStatus(422);
    }

    public function test_password_reset_signs_out_other_devices(): void
    {
        $u = $this->customer('reset@example.com');
        $token = $u->createToken('phone')->plainTextToken;
        $broker = Password::broker();
        $reset = $broker->createToken($u);
        $this->postJson('/api/v1/auth/reset-password', ['token' => $reset, 'email' => 'reset@example.com', 'password' => 'Brand-new-pass-9', 'password_confirmation' => 'Brand-new-pass-9'])->assertOk();
        $this->assertSame(0, $u->tokens()->count());
        $this->postJson('/api/v1/auth/login', ['email' => 'reset@example.com', 'password' => 'Brand-new-pass-9'])->assertOk();
    }

    public function test_deleting_an_account_anonymises_it_but_keeps_order_records(): void
    {
        $this->bankAccount();
        $u = $this->customer('gone@example.com');
        $this->actingAsUser($u);
        $token = $this->guestCart($this->product());
        $number = $this->checkout($token)->assertCreated()->json('data.order.number');
        $this->deleteJson('/api/v1/auth/me', ['password' => 'Secret-password-1'])->assertOk();
        $this->assertDatabaseMissing('users', ['email' => 'gone@example.com']);
        $this->assertDatabaseHas('orders', ['number' => $number]);
    }
}
