<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('shop:expire-orders')->everyFiveMinutes();
Schedule::command('shop:reconcile-payments')->everyFifteenMinutes();
Schedule::command('shop:publish-posts')->everyMinute();
Schedule::command('shop:complete-orders')->daily();
Schedule::command('shop:abandoned-carts')->hourly();
Schedule::command('shop:low-stock-check')->dailyAt('07:00');
Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('model:prune')->daily();
Schedule::command('shop:sync-tracking')->hourly();
Schedule::command('shop:update-rates')->dailyAt('03:00');
Schedule::command('shop:weekly-report')->weeklyOn(1, '08:00');
