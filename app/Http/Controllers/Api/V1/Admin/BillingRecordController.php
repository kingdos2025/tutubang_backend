<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Resources\Api\V1\GenericResource;
use App\Models\AiBillingRecord;
use Illuminate\Http\JsonResponse;

class BillingRecordController extends ApiController
{
    public function index(): JsonResponse
    {
        $this->requireAdmin();
        $query = AiBillingRecord::query()->with('user:id,name,email');

        foreach (['status', 'purpose', 'model_type', 'model', 'user_id'] as $field) {
            if (request()->filled($field)) {
                $query->where($field, request()->input($field));
            }
        }
        if (request()->filled('search')) {
            $keyword = '%'.request()->string('search')->toString().'%';
            $query->where(function ($q) use ($keyword): void {
                $q->where('model', 'like', $keyword)
                    ->orWhere('request_key', 'like', $keyword)
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $keyword)->orWhere('email', 'like', $keyword));
            });
        }

        $perPage = min(max(request()->integer('per_page', 50), 1), 100);

        return $this->success(GenericResource::collection(
            $query->orderByDesc('id')->paginate($perPage)
        ));
    }
}
