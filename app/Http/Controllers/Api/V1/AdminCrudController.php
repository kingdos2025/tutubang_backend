<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ResourceChanged;

abstract class AdminCrudController extends CrudController
{
    protected string $resourceName = 'resources';

    protected function authorizeRead(): void
    {
        $this->requireAdmin();
    }

    protected function authorizeWrite(): void
    {
        $this->requireAdmin();
    }

    protected function afterWrite(string $action, $model): void
    {
        event(new ResourceChanged(
            resource: $this->resourceName,
            action: $action,
            payload: ['id' => $model->id],
            tenantId: isset($model->tenant_id) && $model->tenant_id ? (int) $model->tenant_id : null,
            userId: $this->user()?->id,
        ));
        $this->audit($this->resourceName.'.'.$action, $this->resourceName, $model->id);
    }
}
