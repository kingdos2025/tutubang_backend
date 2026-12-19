<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ResourceChanged;
use App\Http\Resources\Api\V1\GenericResource;
use App\Models\Plugin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PluginController extends AdminCrudController
{
    protected string $model = Plugin::class;

    protected string $resource = GenericResource::class;

    protected string $resourceName = 'plugins';

    protected array $filters = ['source', 'enabled'];

    protected array $searchable = ['name', 'code'];

    public function __construct()
    {
        $rules = [
            'code' => 'required|string|max:191',
            'name' => 'required|string|max:191',
            'version' => 'nullable|string|max:32',
            'description' => 'nullable|string|max:512',
            'author' => 'nullable|string|max:191',
            'source' => 'nullable|in:builtin,market,local',
            'config' => 'nullable|array',
            'permissions' => 'nullable|array',
            'install_path' => 'nullable|string|max:512',
            'enabled' => 'nullable|boolean',
        ];
        $this->storeRules = $rules;
        $this->updateRules = collect($rules)->map(fn (string $r): string => 'sometimes|'.$r)->all();
    }

    public function toggle(int $id): JsonResponse
    {
        $this->requireAdmin();
        $plugin = $this->query()->findOrFail($id);
        $plugin->update(['enabled' => ! $plugin->enabled]);
        $this->afterWrite('toggle', $plugin);

        return $this->success(new GenericResource($plugin), '状态已更新');
    }

    public function settings(int $id, Request $request): JsonResponse
    {
        $this->requireAdmin();
        $plugin = $this->query()->findOrFail($id);
        $data = $request->validate([
            'settings' => 'nullable|array',
            'enabled' => 'nullable|boolean',
        ]);
        $setting = $plugin->settings()->firstOrNew([
            'tenant_id' => $this->tenantId(),
            'user_id' => null,
        ]);
        $setting->fill($data)->save();
        event(new ResourceChanged(
            resource: 'plugin_settings',
            action: 'update',
            payload: ['plugin_id' => $plugin->id, 'setting_id' => $setting->id],
            tenantId: $this->tenantId(),
        ));

        return $this->success(new GenericResource($setting), '设置已保存');
    }
}
