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

class ManagedAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('invite', TenantUser::class);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');

        $this->merge([
            'name' => is_string($name) ? preg_replace('/\s+/u', ' ', trim($name)) : $name,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['bail', 'required', 'string', 'min:2', 'max:120'],
            'role' => ['bail', 'required', Rule::enum(TenantRole::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Indiquez le nom complet de la personne.',
            'name.string' => "Ce nom n'est pas valide.",
            'name.min' => 'Le nom doit contenir au moins 2 caractères.',
            'name.max' => 'Le nom ne peut pas dépasser 120 caractères.',
            'role.required' => 'Choisissez le rôle de la personne.',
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