<?php

use App\Models\ChatSession;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('platform', function ($user): bool {
    return $user->isSuperAdmin();
}, ['guards' => ['sanctum']]);

Broadcast::channel('tenant.{tenantId}', function ($user, int $tenantId): bool {
    return $user->isSuperAdmin() || (int) $user->tenant_id === $tenantId;
}, ['guards' => ['sanctum']]);

Broadcast::channel('user.{userId}', function ($user, int $userId): bool {
    return $user->isSuperAdmin() || (int) $user->id === $userId;
}, ['guards' => ['sanctum']]);

Broadcast::channel('chat.{sessionId}', function ($user, int $sessionId): bool {
    if ($user->isSuperAdmin()) {
        return true;
    }

    return ChatSession::where('id', $sessionId)->where('user_id', $user->id)->exists();
}, ['guards' => ['sanctum']]);
