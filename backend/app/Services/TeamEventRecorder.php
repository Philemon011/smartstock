<?php

namespace App\Services;

use App\Enums\TeamEventType;
use App\Models\TenantMemberEvent;
use App\Support\Tenancy\CurrentTenant;

class TeamEventRecorder
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function record(
        TeamEventType $type,
        ?string $subjectName = null,
        ?string $subjectEmail = null,
        ?string $subjectUserId = null,
        array $data = [],
        ?string $tenantId = null,
        ?string $actorId = null,
    ): void {
        (new TenantMemberEvent)->forceFill([
            'tenant_id' => $tenantId ?? app(CurrentTenant::class)->id(),
            'type' => $type->value,
            'actor_id' => $actorId ?? auth()->id(),
            'subject_user_id' => $subjectUserId,
            'subject_name' => $subjectName,
            'subject_email' => $subjectEmail,
            'data' => $data === [] ? null : $data,
            'created_at' => now(),
        ])->save();
    }
}