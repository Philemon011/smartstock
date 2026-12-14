<?php

namespace App\Models;

use App\Enums\TeamEventType;
use App\Enums\TenantRole;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantMemberEvent extends Model
{
    use BelongsToTenant, HasUlids;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** Une phrase lisible : « Awa a changé le rôle de Kofi : Vendeur → Administrateur. » */
    public function description(): string
    {
        $actor = $this->actor?->name ?? "Quelqu'un";
        $subject = $this->subject_name ?? $this->subject_email ?? 'une personne';
        $data = $this->data ?? [];
        $role = fn (string $key): string => TenantRole::tryFrom((string) ($data[$key] ?? ''))?->label() ?? '—';

        return match (TeamEventType::tryFrom($this->type)) {
            TeamEventType::InvitationSent => "{$actor} a invité {$subject} comme {$role('role')}.",
            TeamEventType::InvitationResent => "{$actor} a renvoyé l'invitation de {$subject}.",
            TeamEventType::InvitationRevoked => "{$actor} a annulé l'invitation de {$subject}.",
            TeamEventType::InvitationAccepted => "{$subject} a rejoint l'équipe comme {$role('role')}.",
            TeamEventType::MemberCreated => "{$actor} a créé le compte de {$subject} comme {$role('role')}.",
            TeamEventType::MemberRoleChanged => "{$actor} a changé le rôle de {$subject} : {$role('from')} → {$role('to')}.",
            TeamEventType::MemberSuspended => "{$actor} a suspendu l'accès de {$subject}.",
            TeamEventType::MemberReactivated => "{$actor} a réactivé l'accès de {$subject}.",
            TeamEventType::MemberRemoved => "{$actor} a retiré {$subject} de l'équipe.",
            TeamEventType::PasswordReset => "{$actor} a réinitialisé le mot de passe de {$subject}.",
            default => "{$actor} a modifié l'équipe.",
        };
    }
}