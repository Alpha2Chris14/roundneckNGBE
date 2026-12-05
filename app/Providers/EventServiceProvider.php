<?php

namespace App\Providers;

use App\Listeners\NotificationSubscriber;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    protected $subscribe = [
        NotificationSubscriber::class,
    ];

    public function shouldDiscoverEvents(): bool
    {
        return false;
    }
}
