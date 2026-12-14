<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TenantRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\TeamRoleRequest;
use App\Http\Resources\TeamEventResource;
use App\Http\Resources\TeamMemberResource;
use App\Models\TenantMemberEvent;
use App\Models\TenantUser;
use App\Services\TeamMemberService;
use App\Support\Team\TeamRules;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class TeamController extends Controller
{
    private const EVENTS_PER_PAGE = 20;

    public function __construct(private readonly TeamMemberService $members)
    {
    }

    public function index(): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', TenantUser::class);

        $current = app(CurrentTenant::class);

        $members = TenantUser::query()
            ->where('tenant_id', $current->id())
            ->with('user')
            ->get()
            ->sortBy(fn (TenantUser $member) => sprintf('%d|%s', TeamRules::rank($member->role), mb_strtolower($member->user->name)))
            ->values();

        return TeamMemberResource::collection($members)->additional([
            'meta' => [
                'assignable_roles' => array_map(
                    fn (TenantRole $role) => ['value' => $role->value, 'label' => $role->label()],
                    TeamRules::assignable($current->role()),
                ),
                'can' => [
                    'invite' => $current->tenant()->isWritable() && Gate::allows('invite', TenantUser::class),
                ],
            ],
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', TenantUser::class);

        $paginator = TenantMemberEvent::query()
            ->with('actor:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::EVENTS_PER_PAGE);

        return response()->json([
            'data' => TeamEventResource::collection($paginator->getCollection())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function updateRole(TeamRoleRequest $request, string $member): TeamMemberResource
    {
        $target = $this->member($member);

        Gate::authorize('manage', $target);

        return TeamMemberResource::make(
            $this->members->changeRole($target, TenantRole::from($request->validated('role'))),
        );
    }

    public function suspend(string $member): TeamMemberResource
    {
        $target = $this->member($member);

        Gate::authorize('manage', $target);

        return TeamMemberResource::make($this->members->suspend($target));
    }

    public function reactivate(string $member): TeamMemberResource
    {
        $target = $this->member($member);

        Gate::authorize('manage', $target);

        return TeamMemberResource::make($this->members->reactivate($target));
    }

    public function destroy(string $member): Response
    {
        $target = $this->member($member);

        Gate::authorize('manage', $target);

        $this->members->remove($target);

        return response()->noContent();
    }

    /**
     * Un membre se retrouve toujours dans l'entreprise active : un identifiant d'une autre entreprise est « introuvable ».
     */
    private function member(string $id): TenantUser
    {
        return TenantUser::query()
            ->where('tenant_id', app(CurrentTenant::class)->id())
            ->with('user')
            ->findOrFail($id);
    }
}