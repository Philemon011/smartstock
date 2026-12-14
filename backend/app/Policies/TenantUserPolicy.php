<?php

namespace App\Policies;

use App\Models\TenantUser;
use App\Models\User;
use App\Support\Team\TeamRules;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Access\Response;

class TenantUserPolicy
{
    private const STAFF = "Seuls le propriétaire et les administrateurs peuvent gérer l'équipe.";

    private const SELF = 'Vous ne pouvez pas modifier votre propre accès.';

    private const HIERARCHY = 'Un administrateur ne peut pas modifier un propriétaire ou un autre administrateur.';

    public function viewAny(User $user): Response
    {
        return $this->staff();
    }

    public function invite(User $user): Response
    {
        return $this->staff();
    }

    public function manage(User $user, TenantUser $member): Response
    {
        $staff = $this->staff();

        if ($staff->denied()) {
            return $staff;
        }

        $current = app(CurrentTenant::class);

        if ($member->tenant_id !== $current->id()) {
            return Response::denyAsNotFound();
        }

        if ($member->user_id === $user->id) {
            return Response::deny(self::SELF);
        }

        return TeamRules::canManage($current->role(), $member->role)
            ? Response::allow()
            : Response::deny(self::HIERARCHY);
    }

    private function staff(): Response
    {
        return app(CurrentTenant::class)->role()->canManageStructure()
            ? Response::allow()
            : Response::deny(self::STAFF);
    }
}