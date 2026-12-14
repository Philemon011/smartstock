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

class TeamInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('invite', TenantUser::class);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        $this->merge([
            'email' => is_string($email) ? mb_strtolower(trim($email)) : $email,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'string', 'email:rfc', 'max:254'],
            'role' => ['bail', 'required', Rule::enum(TenantRole::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => "Indiquez l'adresse email de la personne à inviter.",
            'email.string' => "Cette adresse email n'est pas valide.",
            'email.email' => "Cette adresse email n'est pas valide. Exemple : collaborateur@exemple.com",
            'email.max' => "L'adresse email ne peut pas dépasser 254 caractères.",
            'role.required' => 'Choisissez le rôle de la personne invitée.',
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

            $role = TenantRole::from($this->input('role'));

            if (! TeamRules::canAssign(app(CurrentTenant::class)->role(), $role)) {
                $validator->errors()->add('role', 'Vous ne pouvez pas attribuer ce rôle.');
            }
        }];
    }
}