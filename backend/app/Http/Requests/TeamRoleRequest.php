<?php

namespace App\Http\Requests;

use App\Enums\TenantRole;
use App\Models\TenantUser;
use App\Support\Team\TeamRules;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class TeamRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('invite', TenantUser::class);

        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'role' => ['bail', 'required', Rule::enum(TenantRole::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'role.required' => 'Choisissez le nouveau rôle.',
            'role.enum' => "Ce rôle n'est pas valide.",
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if (! TeamRules::canAssign(app(CurrentTenant::class)->role(), TenantRole::from($this->input('role')))) {
                $validator->errors()->add('role', 'Vous ne pouvez pas attribuer ce rôle.');
            }
        }];
    }
}