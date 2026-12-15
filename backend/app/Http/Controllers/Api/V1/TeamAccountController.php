<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TenantRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\ManagedAccountRequest;
use App\Http\Resources\TeamMemberResource;
use App\Models\TenantUser;
use App\Services\TeamAccountService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class TeamAccountController extends Controller
{
    public function __construct(private readonly TeamAccountService $accounts)
    {
    }

    public function store(ManagedAccountRequest $request): JsonResponse
    {
        $result = $this->accounts->create(
            $request->validated('name'),
            TenantRole::from($request->validated('role')),
        );

        return $this->respond($result, 201);
    }

    public function resetPassword(string $member): JsonResponse
    {
        $target = TenantUser::query()
            ->where('tenant_id', app(CurrentTenant::class)->id())
            ->with('user')
            ->findOrFail($member);

        Gate::authorize('manage', $target);

        return $this->respond($this->accounts->resetPassword($target));
    }

    /**
     * Le mot de passe provisoire n'est montré qu'ici, une seule fois : jamais mis en cache, jamais journalisé.
     *
     * @param  array{member: TenantUser, login: string, password: string}  $result
     */
    private function respond(array $result, int $status = 200): JsonResponse
    {
        return TeamMemberResource::make($result['member'])
            ->additional(['credentials' => ['login' => $result['login'], 'password' => $result['password']]])
            ->response()
            ->setStatusCode($status)
            ->header('Cache-Control', 'no-store');
    }
}