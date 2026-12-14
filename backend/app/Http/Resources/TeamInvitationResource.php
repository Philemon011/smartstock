<?php

namespace App\Http\Resources;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * @mixin \App\Models\TenantInvitation
 */
class TeamInvitationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $manage = app(CurrentTenant::class)->tenant()->isWritable()
            && Gate::inspect('manage', $this->resource)->allowed();

        return [
            'id' => $this->id,
            'email' => $this->email,
            'role' => $this->role->value,
            'role_label' => $this->role->label(),
            'invited_by' => $this->inviter?->name,
            'created_at' => $this->created_at?->toIso8601String(),
            'expires_at' => $this->expires_at->toIso8601String(),
            'last_sent_at' => $this->last_sent_at->toIso8601String(),
            'send_count' => $this->send_count,
            'status' => $this->isExpired() ? 'expired' : 'pending',
            'can' => ['resend' => $manage, 'revoke' => $manage],
        ];
    }
}