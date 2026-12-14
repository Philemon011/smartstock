<?php

namespace App\Policies;

use App\Models\TenantInvitation;
use App\Models\User;
use App\Support\Team\TeamRules;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Auth\Access\Response;

class TenantInvitationPolicy
{
    private const STAFF = "Seuls le propriétaire et les administrateurs peuvent gérer l'équipe.";

    private const HIERARCHY = "Un administrateur ne peut pas gérer l'invitation d'un propriétaire ou d'un administrateur.";

    public function manage(User $user, TenantInvitation $invitation): Response
    {
        $role = app(CurrentTenant::class)->role();

        if (! $role->canManageStructure()) {
            return Response::deny(self::STAFF);
        }

        return TeamRules::canAssign($role, $invitation->role)
            ? Response::allow()
            : Response::deny(self::HIERARCHY);
    }
}