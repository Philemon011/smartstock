<?php

namespace App\Http\Resources;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * @mixin \App\Models\TenantUser
 */
class TeamMemberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $writable = app(CurrentTenant::class)->tenant()->isWritable();
        $manage = $writable && Gate::inspect('manage', $this->resource)->allowed();
        $active = $this->status->value === 'active';

        return [
            'id' => $this->id,
            'user' => [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'email' => $this->user->email,
                'last_login_at' => $this->user->last_login_at?->toIso8601String(),
            ],
            'role' => $this->role->value,
            'role_label' => $this->role->label(),
            'status' => $this->status->value,
            'status_label' => $active ? 'Actif' : 'Suspendu',
            'is_self' => $this->user_id === $request->user()?->id,
            'joined_at' => $this->created_at?->toIso8601String(),
            'can' => [
                'change_role' => $manage,
                'suspend' => $manage && $active,
                'reactivate' => $manage && ! $active,
                'remove' => $manage,
            ],
        ];
    }
}