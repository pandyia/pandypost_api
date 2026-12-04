<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SwitchWorkspaceResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'current_workspace' => [
                'uuid' => $this->workspace->uuid,
                'name' => $this->workspace->name,
                'avatar' => $this->workspace->avatar,
                'is_personal_team' => (bool) $this->workspace->is_personal_team,
                'access_level' => $this->workspace->access_level,
                'blocked' => $this->workspace->blocked,
            ],
            'role' => $this->role->name,
            'permissions' => $this->role->permissions->pluck('name')->all(),
        ];
    }
}
