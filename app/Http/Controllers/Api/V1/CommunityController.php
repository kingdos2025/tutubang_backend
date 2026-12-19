<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\NotificationCreated;
use App\Events\ResourceChanged;
use App\Http\Resources\Api\V1\GenericResource;
use App\Models\Notification;
use App\Models\Character;
use App\Models\User;
use App\Models\UserFavorite;
use App\Models\UserFollow;
use App\Services\TaskProgressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CommunityController extends ApiController
{
    public function leaderboard(): JsonResponse
    {
        $me = $this->user();
        $users = User::query()
            ->where('status', 'active')
            ->withCount('followers')
            ->withExists(['followers as is_following' => fn ($q) => $q->where('user_id', $me?->id ?? 0)])
            ->orderByDesc('level')
            ->orderByDesc('diamonds')
            ->limit(100)
            ->get(['id', 'name', 'avatar', 'level', 'level_name', 'diamonds', 'coins']);

        return $this->success($users->map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'avatar' => $u->avatar,
            'level' => $u->level,
            'level_name' => $u->level_name,
            'diamonds' => $u->diamonds,
            'coins' => $u->coins,
            'followers_count' => (int) $u->followers_count,
            'is_following' => (bool) $u->is_following,
        ])->values());
    }

    public function authors(): JsonResponse
    {
        $me = $this->user();
        $users = User::query()
            ->whereIn('role', ['creator', 'admin', 'super_admin'])
            ->where('status', 'active')
            ->withCount(['characters', 'followers'])
            ->withSum('characters as likes_sum', 'likes_count')
            ->withExists(['followers as is_following' => fn ($q) => $q->where('user_id', $me?->id ?? 0)])
            ->orderByDesc('characters_count')
            ->limit(100)
            ->get(['id', 'name', 'avatar', 'level', 'level_name']);

        return $this->success($users->map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'avatar' => $u->avatar,
            'level' => $u->level,
            'level_name' => $u->level_name,
            'characters_count' => (int) $u->characters_count,
            'likes_count' => (int) ($u->likes_sum ?? 0),
            'followers_count' => (int) $u->followers_count,
            'is_following' => (bool) $u->is_following,
        ])->values());
    }

    public function follow(int $userId): JsonResponse
    {
        $user = $this->user();
        if ($userId === $user->id) {
            return $this->fail('不能关注自己', 422);
        }
        UserFollow::firstOrCreate(['user_id' => $user->id, 'target_user_id' => $userId]);
        $this->broadcast('user_follows', 'create', $userId);

        return $this->success(null, '已关注');
    }

    public function unfollow(int $userId): JsonResponse
    {
        UserFollow::where('user_id', $this->user()->id)->where('target_user_id', $userId)->delete();
        $this->broadcast('user_follows', 'delete', $userId);

        return $this->success(null, '已取消关注');
    }

    public function favorite(int $characterId): JsonResponse
    {
        $favorite = UserFavorite::firstOrCreate(['user_id' => $this->user()->id, 'character_id' => $characterId]);
        if ($favorite->wasRecentlyCreated) {
            Character::whereKey($characterId)->increment('favorites_count');
            app(TaskProgressService::class)->bump($this->user(), 'like_card', 1);
        }
        $this->broadcast('user_favorites', 'create', $characterId);

        return $this->success(null, '已收藏');
    }

    public function unfavorite(int $characterId): JsonResponse
    {
        $deleted = UserFavorite::where('user_id', $this->user()->id)->where('character_id', $characterId)->delete();
        if ($deleted) {
            Character::whereKey($characterId)->where('favorites_count', '>', 0)->decrement('favorites_count');
        }
        $this->broadcast('user_favorites', 'delete', $characterId);

        return $this->success(null, '已取消收藏');
    }

    public function notifications(): JsonResponse
    {
        $query = Notification::where('user_id', $this->user()->id);
        if (request()->boolean('unread')) {
            $query->whereNull('read_at');
        }

        return $this->success(GenericResource::collection($query->orderByDesc('id')->paginate(20)));
    }

    public function markRead(Request $request, int $id): JsonResponse
    {
        $notification = Notification::where('user_id', $this->user()->id)->findOrFail($id);
        $notification->forceFill(['read_at' => $request->input('read_at', now())])->save();

        return $this->success(new GenericResource($notification), '已更新');
    }

    public function notify(Request $request): JsonResponse
    {
        $this->requireAdmin();
        $data = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'type' => 'required|string|max:64',
            'title' => 'required|string|max:191',
            'content' => 'nullable|string',
            'channel' => 'nullable|in:in_app,telegram,email',
        ]);
        $notification = Notification::create($data + ['tenant_id' => $this->tenantId()]);
        event(new NotificationCreated($notification->user_id, $notification->id, $notification->type, $notification->title, $this->tenantId()));
        $this->audit('notification.send', 'notification', $notification->id, [
            'user_id' => $notification->user_id,
            'type' => $notification->type,
            'title' => $notification->title,
            'channel' => $notification->channel,
        ]);

        return $this->success(new GenericResource($notification), '已发送', 201);
    }

    protected function broadcast(string $resource, string $action, int $targetId): void
    {
        event(new ResourceChanged(
            resource: $resource,
            action: $action,
            payload: ['target_id' => $targetId],
            tenantId: $this->tenantId(),
            userId: $this->user()?->id,
        ));
    }
}
