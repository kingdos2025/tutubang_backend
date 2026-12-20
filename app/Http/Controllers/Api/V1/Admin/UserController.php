<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Events\ResourceChanged;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserController extends ApiController
{
    public function index(): JsonResponse
    {
        $this->requireAdmin();
        $query = User::query()->with(['profile', 'wallet']);

        if (request()->filled('tenant_id')) {
            $query->where('tenant_id', request()->integer('tenant_id'));
        }
        if (request()->filled('status')) {
            $query->where('status', request()->string('status')->toString());
        }
        if (request()->filled('search')) {
            $keyword = '%'.request()->string('search')->toString().'%';
            $query->where(fn ($q) => $q->where('name', 'like', $keyword)->orWhere('email', 'like', $keyword));
        }

        $perPage = min(max(request()->integer('per_page', 50), 1), 100);

        return $this->success(UserResource::collection($query->orderByDesc('id')->paginate($perPage)));
    }

    public function show(int $id): JsonResponse
    {
        $this->requireAdmin();

        return $this->success(new UserResource(User::with(['profile', 'wallet', 'tenant'])->findOrFail($id)));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->requireAdmin();
        $data = $request->validate([
            'status' => 'sometimes|in:active,banned,pending',
            'role' => 'sometimes|in:super_admin,admin,creator,user',
            'tenant_id' => 'nullable|integer|exists:tenants,id',
            'name' => 'sometimes|string|max:191',
            'phone' => 'nullable|string|max:32',
            'level' => 'sometimes|integer|min:0',
            'level_name' => 'nullable|string|max:64',
        ]);

        $user = User::findOrFail($id);
        $user->update($data);
        event(new ResourceChanged(
            resource: 'users',
            action: 'update',
            payload: ['id' => $user->id, 'status' => $user->status, 'role' => $user->role],
            tenantId: $user->tenant_id ? (int) $user->tenant_id : null,
            userId: $user->id,
        ));
        $this->audit('user.update', 'user', $user->id, $data);

        return $this->success(new UserResource($user->fresh(['profile', 'wallet'])), '已更新');
    }

    public function destroy(int $id): JsonResponse
    {
        $this->requireAdmin();
        $user = User::findOrFail($id);
        $user->delete();
        $this->audit('user.delete', 'user', $user->id);

        return $this->success(null, '已删除');
    }
}
