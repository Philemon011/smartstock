<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TenantRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\TeamInvitationRequest;
use App\Http\Resources\TeamInvitationResource;
use App\Models\TenantInvitation;
use App\Models\TenantUser;
use App\Services\TeamInvitationService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class TeamInvitationController extends Controller
{
    public function __construct(private readonly TeamInvitationService $invitations)
    {
    }

    public function index(): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', TenantUser::class);

        $invitations = TenantInvitation::query()
            ->pending()
            ->with('inviter:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return TeamInvitationResource::collection($invitations)->additional([
            'meta' => [
                'can' => [
                    'invite' => app(CurrentTenant::class)->tenant()->isWritable() && Gate::allows('invite', TenantUser::class),
                ],
            ],
        ]);
    }

    public function store(TeamInvitationRequest $request): JsonResponse
    {
        $invitation = $this->invitations->invite(
            $request->validated('email'),
            TenantRole::from($request->validated('role')),
        );

        return TeamInvitationResource::make($invitation)->response()->setStatusCode(201);
    }

    public function resend(TenantInvitation $invitation): TeamInvitationResource
    {
        $this->authorizePending($invitation);

        return TeamInvitationResource::make($this->invitations->resend($invitation));
    }

    public function destroy(TenantInvitation $invitation): Response
    {
        $this->authorizePending($invitation);

        $this->invitations->revoke($invitation);

        return response()->noContent();
    }

    private function authorizePending(TenantInvitation $invitation): void
    {
        abort_unless($invitation->isPending(), 404);

        Gate::authorize('manage', $invitation);
    }
}