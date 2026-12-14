<?php

namespace App\Services;

use App\Enums\MembershipStatus;
use App\Enums\TeamEventType;
use App\Enums\TenantRole;
use App\Exceptions\BusinessRuleException;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeamMemberService
{
    public function __construct(private readonly TeamEventRecorder $events)
    {
    }

    public function changeRole(TenantUser $member, TenantRole $role): TenantUser
    {
        return DB::transaction(function () use ($member, $role): TenantUser {
            $this->lockTenant();
            $member->refresh()->load('user');

            if ($member->role === $role) {
                throw ValidationException::withMessages(['role' => 'Cette personne a déjà ce rôle.']);
            }

            if ($role !== TenantRole::Owner) {
                $this->assertKeepsAnOwner($member);
            }

            $previous = $member->role;

            $member->forceFill(['role' => $role])->save();

            $this->record(TeamEventType::MemberRoleChanged, $member, ['from' => $previous->value, 'to' => $role->value]);

            return $member;
        });
    }

    public function suspend(TenantUser $member): TenantUser
    {
        return DB::transaction(function () use ($member): TenantUser {
            $this->lockTenant();
            $member->refresh()->load('user');

            if ($member->status === MembershipStatus::Suspended) {
                throw new BusinessRuleException('Cet accès est déjà suspendu.', 'member_already_suspended');
            }

            $this->assertKeepsAnOwner($member);

            $member->forceFill(['status' => MembershipStatus::Suspended])->save();

            $this->record(TeamEventType::MemberSuspended, $member);

            return $member;
        });
    }

    public function reactivate(TenantUser $member): TenantUser
    {
        return DB::transaction(function () use ($member): TenantUser {
            $this->lockTenant();
            $member->refresh()->load('user');

            if ($member->status === MembershipStatus::Active) {
                throw new BusinessRuleException('Cet accès est déjà actif.', 'member_already_active');
            }

            $member->forceFill(['status' => MembershipStatus::Active])->save();

            $this->record(TeamEventType::MemberReactivated, $member);

            return $member;
        });
    }

    public function remove(TenantUser $member): void
    {
        DB::transaction(function () use ($member): void {
            $this->lockTenant();
            $member->refresh()->load('user');

            $this->assertKeepsAnOwner($member);

            $this->record(TeamEventType::MemberRemoved, $member);

            TenantUser::query()->whereKey($member->getKey())->delete();
        });
    }

    /**
     * Une entreprise garde toujours un propriétaire actif (la base le garantit aussi, en dernier recours).
     */
    private function assertKeepsAnOwner(TenantUser $member): void
    {
        if ($member->role !== TenantRole::Owner || $member->status !== MembershipStatus::Active) {
            return;
        }

        $others = TenantUser::query()
            ->where('tenant_id', $member->tenant_id)
            ->where('role', TenantRole::Owner->value)
            ->where('status', MembershipStatus::Active->value)
            ->whereKeyNot($member->getKey())
            ->count();

        if ($others === 0) {
            throw new BusinessRuleException(
                'Une entreprise doit toujours avoir au moins un propriétaire actif.',
                'last_owner',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function record(TeamEventType $type, TenantUser $member, array $data = []): void
    {
        $this->events->record($type, $member->user->name, $member->user->email, $member->user_id, $data);
    }

    private function lockTenant(): void
    {
        Tenant::query()->whereKey(app(CurrentTenant::class)->id())->lockForUpdate()->firstOrFail();
    }
}