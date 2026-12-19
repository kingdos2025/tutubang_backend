<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GenericResource extends JsonResource
{
    protected array $hidden = [
        'api_key_encrypted',
        'proxy_password_encrypted',
        'config_encrypted',
        'password',
        'remember_token',
    ];

    public function toArray(Request $request): array
    {
        $data = parent::toArray($request);

        foreach ($this->hidden as $field) {
            unset($data[$field]);
        }

        return $data;
    }
}
