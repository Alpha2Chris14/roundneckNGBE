<?php

use App\Models\Conversation;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('conversation.{id}', function ($user, $id) {
    $c = Conversation::find($id);
    if (! $c) {
        return false;
    }
    return $user->isStaff() ? $user->hasPermission('support.view') : $c->user_id === $user->id;
});

Broadcast::channel('admin.notifications', fn ($user) => $user->isStaff());

Broadcast::channel('App.Models.User.{id}', fn ($user, $id) => (int) $user->id === (int) $id);
