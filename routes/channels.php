<?php

use App\Models\AiConversation;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('conversation.{conversationId}', function ($user, int $conversationId) {
    $conversation = AiConversation::query()->find($conversationId);

    return $conversation !== null && Gate::forUser($user)->allows('view', $conversation);
});
