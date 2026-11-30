<?php

namespace App\Listeners;

use App\Models\Cart;
use App\Models\Order;
use Illuminate\Auth\Events\Verified;

/** Guest checkout -> account creation afterwards: once the email is VERIFIED, past guest orders join the account. */
class AttachGuestOrders
{
    public function handle(Verified $event): void
    {
        $user = $event->user;
        Order::whereNull('user_id')->where('email', strtolower($user->email))->update(['user_id' => $user->id]);
    }
}
