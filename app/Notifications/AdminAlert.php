<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/** In-app alert for staff (database + real-time broadcast). Read state is per staff member. */
class AdminAlert extends Notification
{
    use Queueable;

    public function __construct(public string $kind, public string $title, public ?string $body = null, public ?string $url = null, public array $data = []) {}

    public function via(object $notifiable): array
    {
        $driver = config('broadcasting.default');
        return ($driver === null || $driver === 'null') ? ['database'] : ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        return ['kind' => $this->kind, 'title' => $this->title, 'body' => $this->body, 'url' => $this->url, 'data' => $this->data];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }
}
