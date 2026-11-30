<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Auth\Notifications\VerifyEmail;
use Tests\Concerns\BuildsShop;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase, BuildsShop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedShop();
    }

    public function test_register_login_and_me(): void
    {
        Notification::fake();
        $res = $this->postJson('/api/v1/auth/register', ['name' => 'Ada', 'email' => 'ada@example.com', 'password' => 'Secret-password-1', 'password_confirmation' => 'Secret-password-1'])->assertCreated();
        $this->assertNotEmpty($res->json('token'));
        Notification::assertSentTo(User::where('email', 'ada@example.com')->first(), VerifyEmail::class);

        $login = $this->postJson('/api/v1/auth/login', ['email' => 'ada@example.com', 'password' => 'Secret-password-1'])->assertOk();
        $this->withToken($login->json('token'))->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('user.email', 'ada@example.com');
    }

    public function test_cannot_self_promote_to_staff_via_mass_assignment(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'Eve', 'email' => 'eve@example.com', 'password' => 'Secret-password-1', 'password_confirmation' => 'Secret-password-1',
            'type' => 'staff', 'status' => 'active', 'email_verified_at' => now()->toDateTimeString()])->assertCreated();
        $u = User::where('email', 'eve@example.com')->first();
        $this->assertSame('customer', $u->type);
        $this->assertNull($u->email_verified_at);
    }

    public function test_wrong_password_gives_generic_error_and_locks_after_five_tries(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->customer('lock@example.com');
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => 'lock@example.com', 'password' => 'nope'.$i])->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/login', ['email' => 'lock@example.com', 'password' => 'Secret-password-1'])->assertStatus(423);
        // unknown user looks identical to a wrong password
        $this->postJson('/api/v1/auth/login', ['email' => 'ghost@example.com', 'password' => 'x'])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_forgot_password_never_reveals_whether_email_exists(): void
    {
        $this->customer('known@example.com');
        $a = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'known@example.com'])->assertOk()->json('message');
        $b = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'unknown@example.com'])->assertOk()->json('message');
        $this->assertSame($a, $b);
    }

    public function test_google_sign_in_creates_verified_customer_and_rejects_wrong_audience(): void
    {
        Http::fake(['oauth2.googleapis.com/*' => Http::response([
            'aud' => 'test-client-id', 'iss' => 'https://accounts.google.com', 'sub' => 'g-123', 'email' => 'guser@example.com', 'email_verified' => 'true', 'name' => 'G User',
        ])]);
        $res = $this->postJson('/api/v1/auth/google', ['id_token' => 'abc'])->assertOk();
        $u = User::where('email', 'guser@example.com')->first();
        $this->assertNotNull($u->email_verified_at);
        $this->assertSame('customer', $u->type);
        $this->assertNotEmpty($res->json('token'));

        Http::fake(['oauth2.googleapis.com/*' => Http::response(['aud' => 'someone-elses-client', 'iss' => 'accounts.google.com', 'sub' => 'x', 'email' => 'bad@example.com', 'email_verified' => 'true'])]);
        $this->postJson('/api/v1/auth/google', ['id_token' => 'abc'])->assertStatus(422);
    }

    public function test_staff_cannot_use_google_sign_in(): void
    {
        $this->owner();
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['aud' => 'test-client-id', 'iss' => 'accounts.google.com', 'sub' => 'g-9', 'email' => 'boss@example.com', 'email_verified' => 'true'])]);
        $this->postJson('/api/v1/auth/google', ['id_token' => 'abc'])->assertStatus(403);
    }

    public function test_staff_two_factor_is_enforced_at_login(): void
    {
        $owner = $this->owner();
        $this->actingAsUser($owner);
        $secret = $this->postJson('/api/v1/auth/2fa/enable')->assertOk()->json('secret');
        $code = \App\Support\Totp::code($secret, intdiv(time(), 30));
        $this->postJson('/api/v1/auth/2fa/confirm', ['code' => $code])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => 'boss@example.com', 'password' => 'Secret-password-1'])->assertStatus(422)->assertJsonPath('code', 'otp_required');
        $this->postJson('/api/v1/auth/login', ['email' => 'boss@example.com', 'password' => 'Secret-password-1', 'otp' => '000000'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['email' => 'boss@example.com', 'password' => 'Secret-password-1', 'otp' => $code])->assertOk();
    }

    public function test_guest_orders_attach_after_email_verification(): void
    {
        $v = $this->product();
        $this->bankAccount();
        $token = $this->guestCart($v);
        $order = $this->checkout($token)->assertCreated()->json('data');
        $number = $order['order']['number'];

        $res = $this->postJson("/api/v1/orders/$number/create-account", ['token' => $order['order_token'], 'password' => 'Secret-password-1', 'password_confirmation' => 'Secret-password-1'])->assertCreated();
        $user = User::where('email', 'buyer@example.com')->first();
        $this->assertNull(\App\Models\Order::where('number', $number)->value('user_id'));   // not attached until verified

        $user->markEmailAsVerified();
        event(new \Illuminate\Auth\Events\Verified($user));
        $this->assertSame($user->id, \App\Models\Order::where('number', $number)->value('user_id'));
    }

    public function test_login_endpoint_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => 'spray@example.com', 'password' => 'x'.$i]);
        }
        $this->postJson('/api/v1/auth/login', ['email' => 'spray@example.com', 'password' => 'x'])->assertStatus(429);
    }
}
