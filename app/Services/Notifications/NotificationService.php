<?php

namespace App\Services\Notifications;

use App\Mail\TemplatedMail;
use App\Models\NotificationLog;
use App\Models\NotificationTemplate;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Throwable;

class NotificationService
{
    /** Send a templated customer message (email channel; SMS/WhatsApp/push plug in as more channels). */
    public function sendToCustomer(string $key, string $email, array $vars = [], ?User $user = null): void
    {
        $tpl = NotificationTemplate::where('key', $key)->where('channel', 'mail')->first();
        $default = DefaultTemplates::all()[$key] ?? null;

        if ($tpl && ! $tpl->is_active) {
            return;
        }
        $subject = $tpl->subject ?? ($default[0] ?? null);
        $body = $tpl->body ?? ($default[1] ?? null);
        if (! $subject || ! $body) {
            Log::warning("No notification template for $key");
            return;
        }
        $transactional = $tpl?->is_transactional ?? true;
        if (! $transactional && $user && ! $user->marketing_opt_in) {
            return;   // marketing messages respect opt-in; transactional are always sent
        }

        $vars += ['store' => config('shop.name')];
        $search = array_map(fn ($k) => '{{'.$k.'}}', array_keys($vars));
        $replace = array_map(fn ($v) => (string) $v, array_values($vars));
        $subject = str_replace($search, $replace, $subject);
        $body = trim(preg_replace('/\{\{[a-z_]+\}\}/', '', str_replace($search, $replace, $body)));

        $log = NotificationLog::create(['template_key' => $key, 'channel' => 'mail', 'recipient' => $email, 'subject' => $subject, 'status' => 'queued']);
        try {
            Mail::to($email)->queue(new TemplatedMail($subject, $body));
        } catch (Throwable $e) {
            $log->update(['status' => 'failed', 'error' => substr($e->getMessage(), 0, 500)]);
            Log::error('Notification failed', ['key' => $key, 'error' => $e->getMessage()]);
        }
    }

    /** Alert every active staff member holding $permission. */
    public function alertStaff(string $permission, \App\Notifications\AdminAlert $alert): void
    {
        $staff = User::where('type', 'staff')->where('status', 'active')->get()
            ->filter(fn (User $u) => $u->hasPermission($permission));
        if ($staff->isNotEmpty()) {
            Notification::send($staff, $alert);
        }
    }
}
