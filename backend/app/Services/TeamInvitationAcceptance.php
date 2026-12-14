<?php

namespace App\Services;

use App\Enums\TeamEventType;
use App\Exceptions\BusinessRuleException;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Team\TeamRules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class TeamInvitationAcceptance
{
    public function __construct(private readonly TeamEventRecorder $events)
    {
    }

    /**
     * Retrouve une invitation par son lien. Les requêtes ne sont pas limitées à une entreprise : la personne n'est pas connectée.
     */
    public function lookup(string $token): ?TenantInvitation
    {
        if (trim($token) === '') {
            return null;
        }

        return TenantInvitation::withoutGlobalScopes()
            ->with(['tenant', 'inviter:id,name'])
            ->where('token_hash', TeamInvitationService::hash($token))
            ->first();
    }

    /**
     * Ce que la page d'invitation peut afficher : rien de plus que nécessaire selon l'état du lien.
     *
     * @return array<string, mixed>
     */
    public function preview(TenantInvitation $invitation): array
    {
        $status = $this->status($invitation);
        $data = ['status' => $status];

        if ($status === 'valid' || $status === 'expired') {
            $data['tenant_name'] = $invitation->tenant->name;
        }

        if ($status === 'valid') {
            $data += [
                'role' => $invitation->role->value,
                'role_label' => $invitation->role->label(),
                'email' => $invitation->email,
                'inviter_name' => $invitation->inviter?->name,
                'expires_at' => $invitation->expires_at->toIso8601String(),
                'account_exists' => User::query()->where('email', $invitation->email)->exists(),
            ];
        }

        return $data;
    }

    /**
     * Contrôles faits avant de demander quoi que ce soit à la personne (et refaits sous verrou à l'acceptation).
     */
    public function assertAcceptable(TenantInvitation $invitation, ?User $current): void
    {
        $this->assertUsable($invitation);
        $this->assertInviterStillAllowed($invitation);

        if ($current !== null) {
            if ($current->email !== $invitation->email) {
                throw new BusinessRuleException(
                    "Cette invitation est destinée à {$invitation->email}. Vous êtes connecté avec un autre compte : déconnectez-vous, puis ouvrez de nouveau le lien.",
                    'invitation_wrong_account',
                );
            }

            return;
        }

        if (User::query()->where('email', $invitation->email)->exists()) {
            throw new BusinessRuleException(
                "Un compte existe déjà pour cette adresse : connectez-vous pour accepter l'invitation.",
                'account_exists',
            );
        }
    }

    /**
     * Fait entrer la personne dans l'entreprise. Sans compte, il est créé avec l'email déjà confirmé.
     *
     * @param  array{name: string, password: string}|null  $account
     * @return array{user: User, tenant: Tenant, created: bool}
     */
    public function accept(string $token, ?User $current, ?array $account): array
    {
        try {
            return DB::transaction(function () use ($token, $current, $account): array {
                $invitation = TenantInvitation::withoutGlobalScopes()
                    ->where('token_hash', TeamInvitationService::hash($token))
                    ->lockForUpdate()
                    ->first();

                if ($invitation === null) {
                    throw new BusinessRuleException("Ce lien d'invitation n'est pas valide.", 'invitation_not_found');
                }

                $this->assertAcceptable($invitation, $current);

                $tenant = Tenant::query()->findOrFail($invitation->tenant_id);
                $created = $current === null;

                if ($created) {
                    $user = User::create([
                        'name' => $account['name'],
                        'email' => $invitation->email,
                        'password' => $account['password'],
                    ]);
                    $user->forceFill(['email_verified_at' => now()])->save();
                } else {
                    $user = $current;
                }

                $alreadyMember = TenantUser::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('user_id', $user->id)
                    ->exists();

                if ($alreadyMember) {
                    throw new BusinessRuleException('Vous faites déjà partie de cette entreprise.', 'already_member');
                }

                $tenant->memberships()->create(['user_id' => $user->id, 'role' => $invitation->role]);

                $invitation->forceFill(['accepted_at' => now(), 'accepted_by' => $user->id])->save();

                $this->events->record(
                    TeamEventType::InvitationAccepted,
                    $user->name,
                    $user->email,
                    $user->id,
                    ['role' => $invitation->role->value],
                    $tenant->id,
                    $user->id,
                );

                return ['user' => $user, 'tenant' => $tenant, 'created' => $created];
            });
        } catch (UniqueConstraintViolationException) {
            // Deux acceptations simultanées avec la même adresse : la seconde trouve le compte déjà créé.
            throw new BusinessRuleException(
                "Un compte existe déjà pour cette adresse : connectez-vous pour accepter l'invitation.",
                'account_exists',
            );
        }
    }

    // ------------------------------------------------------------------ Outils

    private function status(TenantInvitation $invitation): string
    {
        return match (true) {
            $invitation->accepted_at !== null => 'accepted',
            $invitation->revoked_at !== null => 'revoked',
            $invitation->isExpired() => 'expired',
            default => 'valid',
        };
    }

    private function assertUsable(TenantInvitation $invitation): void
    {
        match ($this->status($invitation)) {
            'accepted' => throw new BusinessRuleException('Cette invitation a déjà été utilisée.', 'invitation_used'),
            'revoked' => throw new BusinessRuleException(
                'Cette invitation a été annulée. Demandez-en une nouvelle à la personne qui vous a invité.',
                'invitation_revoked',
            ),
            'expired' => throw new BusinessRuleException(
                'Cette invitation a expiré. Demandez-en une nouvelle à la personne qui vous a invité.',
                'invitation_expired',
            ),
            default => null,
        };
    }

    /**
     * Une invitation n'est valable que tant que la personne qui l'a envoyée a encore le droit de l'envoyer.
     */
    private function assertInviterStillAllowed(TenantInvitation $invitation): void
    {
        $inviter = TenantUser::query()
            ->where('tenant_id', $invitation->tenant_id)
            ->where('user_id', $invitation->invited_by)
            ->first();

        if ($inviter === null || ! $inviter->isActive() || ! TeamRules::canAssign($inviter->role, $invitation->role)) {
            throw new BusinessRuleException(
                "Cette invitation n'est plus valide : la personne qui vous a invité n'a plus les droits nécessaires. Demandez une nouvelle invitation.",
                'invitation_invalid',
            );
        }
    }
}