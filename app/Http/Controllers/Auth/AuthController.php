<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Services\Access\PermissionService;
use App\Support\Permissions;
use App\Support\Totp;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const MAX_FAILED = 5;

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'phone' => ['nullable', 'string', 'max:32'],
            'marketing_opt_in' => ['sometimes', 'boolean'],
            'device_name' => ['sometimes', 'string', 'max:80'],
        ]);
        $data['email'] = strtolower($data['email']);

        $user = User::create(collect($data)->only(['name', 'email', 'password', 'phone', 'marketing_opt_in'])->all());
        $user->sendEmailVerificationNotification();

        return response()->json(['user' => $this->present($user), 'token' => $this->token($user, $data['device_name'] ?? 'web')], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'], 'password' => ['required', 'string'],
            'device_name' => ['sometimes', 'string', 'max:80'], 'otp' => ['sometimes', 'string', 'max:10'],
        ]);
        $user = User::where('email', strtolower($data['email']))->first();

        if ($user && $user->locked_until && $user->locked_until->isFuture()) {
            return response()->json(['message' => 'Too many failed attempts. Try again later.', 'code' => 'locked'], 423);
        }
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            if ($user) {
                $failedLogins = (int) $user->failed_logins + 1;
                if ($failedLogins >= self::MAX_FAILED) {
                    $user->forceFill(['locked_until' => now()->addMinutes(15), 'failed_logins' => 0])->save();
                } else {
                    $user->forceFill(['failed_logins' => $failedLogins])->save();
                }
            }
            throw ValidationException::withMessages(['email' => ['These credentials do not match our records.']]);   // same message either way: no user enumeration
        }
        if ($user->status !== 'active') {
            return response()->json(['message' => 'This account is suspended.', 'code' => 'suspended'], 403);
        }
        if ($user->isStaff() && $user->hasTwoFactor()) {
            if (empty($data['otp'])) {
                return response()->json(['message' => 'Enter your authentication code.', 'code' => 'otp_required'], 422);
            }
            if (! Totp::verify($user->two_factor_secret, $data['otp'])) {
                throw ValidationException::withMessages(['otp' => ['Invalid authentication code.']]);
            }
        }

        $user->update(['failed_logins' => 0, 'locked_until' => null, 'last_login_at' => now()]);
        if ($user->isStaff()) {
            AuditLog::record('auth.staff_login', $user, [], $user->id);
        }

        return response()->json(['user' => $this->present($user), 'token' => $this->token($user, $data['device_name'] ?? 'web')]);
    }

    /** Sign in with Google: the frontend/mobile app sends the Google ID token, we verify it server-side. */
    public function google(Request $request): JsonResponse
    {
        $data = $request->validate(['id_token' => ['required', 'string'], 'device_name' => ['sometimes', 'string', 'max:80']]);

        $clientId = config('shop.google.client_id');
        $res = Http::timeout(8)->get('https://oauth2.googleapis.com/tokeninfo', ['id_token' => $data['id_token']]);
        $info = $res->json();
        if (! $clientId || ! $res->ok() || ($info['aud'] ?? null) !== $clientId
            || ! in_array($info['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)
            || filter_var($info['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN) !== true) {
            throw ValidationException::withMessages(['id_token' => ['Google sign-in failed.']]);
        }

        $email = strtolower($info['email']);
        $user = User::where('google_id', $info['sub'])->first() ?? User::where('email', $email)->first();

        if ($user && $user->isStaff()) {
            return response()->json(['message' => 'Staff accounts must sign in with email, password and 2FA.'], 403);
        }
        if ($user && $user->status !== 'active') {
            return response()->json(['message' => 'This account is suspended.'], 403);
        }
        if (! $user) {
            $user = new User(['name' => $info['name'] ?? Str::before($email, '@'), 'email' => $email, 'password' => Str::random(40)]);
            $user->forceFill(['google_id' => $info['sub'], 'avatar_url' => $info['picture'] ?? null, 'email_verified_at' => now()])->save();
            event(new Verified($user));   // attaches earlier guest orders
        } else {
            $user->forceFill(['google_id' => $user->google_id ?: $info['sub'], 'avatar_url' => $user->avatar_url ?: ($info['picture'] ?? null)]);
            if (! $user->email_verified_at) {
                $user->forceFill(['email_verified_at' => now()]);
                $user->save();
                event(new Verified($user));
            }
            $user->forceFill(['last_login_at' => now()])->save();
        }

        return response()->json(['user' => $this->present($user), 'token' => $this->token($user, $data['device_name'] ?? 'google')]);
    }

    public function verifyEmail(Request $request, int $id, string $hash)
    {
        $user = User::findOrFail($id);
        abort_unless(hash_equals(sha1($user->getEmailForVerification()), $hash), 403, 'Invalid verification link.');
        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }

        return redirect(rtrim(config('shop.frontend_url'), '/').'/email-verified');
    }

    public function resendVerification(Request $request): JsonResponse
    {
        if (! $request->user()->hasVerifiedEmail()) {
            $request->user()->sendEmailVerificationNotification();
        }

        return response()->json(['message' => 'Verification email sent.']);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email']]);
        PasswordBroker::sendResetLink(['email' => strtolower($request->email)]);

        // Always the same answer: never reveal whether the email exists.
        return response()->json(['message' => 'If that email is registered, a reset link has been sent.']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate(['token' => ['required'], 'email' => ['required', 'email'], 'password' => ['required', 'confirmed', Password::defaults()]]);

        $status = PasswordBroker::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->forceFill(['password' => $password, 'failed_logins' => 0, 'locked_until' => null, 'must_change_password' => false])->save();
                $user->tokens()->delete();   // reset logs out every device
                event(new PasswordReset($user));
            }
        );
        if ($status !== PasswordBroker::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => ['This reset link is invalid or has expired.']]);
        }

        return response()->json(['message' => 'Password updated. Please sign in.']);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $this->present($request->user())]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:32'],
            'locale' => ['sometimes', 'string', 'max:8'], 'marketing_opt_in' => ['sometimes', 'boolean'],
            'email' => ['sometimes', 'email', 'max:190', 'unique:users,email,'.$user->id], 'current_password' => ['required_with:email', 'string'],
        ]);
        if (isset($data['email']) && strtolower($data['email']) !== $user->email) {
            if (! Hash::check($data['current_password'], $user->password)) {
                throw ValidationException::withMessages(['current_password' => ['Incorrect password.']]);
            }
            $user->forceFill(['email' => strtolower($data['email']), 'email_verified_at' => null])->save();
            $user->sendEmailVerificationNotification();
        }
        $user->update(collect($data)->only(['name', 'phone', 'locale', 'marketing_opt_in'])->all());

        return response()->json(['user' => $this->present($user->fresh())]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $request->validate(['current_password' => ['required'], 'password' => ['required', 'confirmed', Password::defaults()]]);
        $user = $request->user();
        if (! Hash::check($request->current_password, $user->password)) {
            throw ValidationException::withMessages(['current_password' => ['Incorrect password.']]);
        }
        $user->forceFill(['password' => $request->password, 'must_change_password' => false])->save();
        $user->tokens()->where('id', '!=', $user->currentAccessToken()->id)->delete();

        return response()->json(['message' => 'Password changed. Other devices were signed out.']);
    }

    public function sessions(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken()->id;

        return response()->json(['data' => $request->user()->tokens()->latest('id')->get()->map(fn ($t) => [
            'id' => $t->id, 'name' => $t->name, 'last_used_at' => $t->last_used_at, 'created_at' => $t->created_at, 'current' => $t->id === $current,
        ])]);
    }

    public function revokeSession(Request $request, int $id): JsonResponse
    {
        $request->user()->tokens()->where('id', $id)->delete();

        return response()->json(['message' => 'Session revoked.']);
    }

    /** Soft delete + anonymise. Orders keep the email on the order itself (tax/legal records). */
    public function deleteAccount(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required']]);
        $user = $request->user();
        if (! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages(['password' => ['Incorrect password.']]);
        }
        abort_if($user->isStaff(), 403, 'Staff accounts are removed by an administrator.');
        DB::transaction(function () use ($user) {
            $user->tokens()->delete();
            $user->addresses()->delete();
            $user->forceFill([
                'name' => 'Deleted user', 'email' => 'deleted+'.$user->id.'@invalid.local', 'phone' => null,
                'google_id' => null, 'avatar_url' => null, 'password' => Str::random(40), 'marketing_opt_in' => false,
            ])->save();
            $user->delete();
        });

        return response()->json(['message' => 'Your account was deleted.']);
    }

    // ---------------------------------------------------------------- staff 2FA + invitations

    public function enableTwoFactor(Request $request): JsonResponse
    {
        $user = $request->user();
        $secret = Totp::generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => null])->save();

        return response()->json(['secret' => $secret, 'otpauth_uri' => Totp::uri($secret, $user->email, config('shop.name'))]);
    }

    public function confirmTwoFactor(Request $request): JsonResponse
    {
        $request->validate(['code' => ['required', 'string']]);
        $user = $request->user();
        abort_unless($user->two_factor_secret && Totp::verify($user->two_factor_secret, $request->code), 422, 'Invalid code.');
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        AuditLog::record('auth.2fa_enabled', $user);

        return response()->json(['message' => 'Two-factor authentication enabled.']);
    }

    public function disableTwoFactor(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required'], 'code' => ['required', 'string']]);
        $user = $request->user();
        abort_unless(Hash::check($request->password, $user->password), 422, 'Incorrect password.');
        abort_unless($user->two_factor_secret && Totp::verify($user->two_factor_secret, $request->code), 422, 'Invalid code.');
        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
        AuditLog::record('auth.2fa_disabled', $user);

        return response()->json(['message' => 'Two-factor authentication disabled.']);
    }

    public function acceptInvite(Request $request, PermissionService $perms): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'], 'name' => ['required', 'string', 'max:120'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);
        $invite = StaffInvitation::where('token_hash', hash('sha256', $data['token']))->whereNull('accepted_at')->where('expires_at', '>', now())->first();
        abort_unless($invite, 422, 'This invitation is invalid or has expired.');
        abort_if(User::where('email', $invite->email)->exists(), 422, 'An account with this email already exists.');

        $user = DB::transaction(function () use ($invite, $data, $perms) {
            $user = new User(['name' => $data['name'], 'email' => $invite->email, 'password' => $data['password']]);
            $user->forceFill(['type' => 'staff', 'email_verified_at' => now()])->save();
            $user->roles()->sync($invite->role_ids);
            $invite->update(['accepted_at' => now()]);
            $perms->flush();

            return $user;
        });
        AuditLog::record('staff.invitation_accepted', $user, ['roles' => $invite->role_ids], $user->id);

        return response()->json(['user' => $this->present($user), 'token' => $this->token($user, 'web')], 201);
    }

    // ---------------------------------------------------------------- helpers

    private function token(User $user, string $device): string
    {
        $expires = $user->isStaff() ? now()->addHours(12) : now()->addDays(30);

        return $user->createToken($device, ['*'], $expires)->plainTextToken;
    }

    private function present(User $user): array
    {
        $out = [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'type' => $user->type,
            'locale' => $user->locale, 'avatar_url' => $user->avatar_url, 'marketing_opt_in' => $user->marketing_opt_in,
            'email_verified' => $user->hasVerifiedEmail(), 'has_google' => (bool) $user->google_id,
        ];
        if ($user->isStaff()) {
            $perms = app(PermissionService::class)->forUser($user);
            $out += [
                'permissions' => in_array('*', $perms, true) ? Permissions::all() : $perms,
                'two_factor_enabled' => $user->hasTwoFactor(), 'must_change_password' => $user->must_change_password,
                'roles' => $user->roles()->pluck('name'),
            ];
        }

        return $out;
    }
}
