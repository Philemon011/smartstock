<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\MeResource;
use App\Support\PasswordRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ChangePasswordController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:128'],
            'password' => PasswordRules::rules(),
        ], [
            'current_password.required' => 'Saisissez votre mot de passe actuel.',
            'current_password.string' => "Votre mot de passe actuel n'est pas valide.",
            'current_password.max' => 'Votre mot de passe ne peut pas dépasser 128 caractères.',
            ...PasswordRules::messages(),
        ]);

        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'Le mot de passe actuel est incorrect.']);
        }

        if (Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => "Le nouveau mot de passe doit être différent de l'actuel."]);
        }

        $user->forceFill([
            'password' => $data['password'],
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->setRememberToken(Str::random(60));
        $user->save();

        // Les autres appareils sont déconnectés : seule la session en cours reste ouverte.
        DB::table('sessions')
            ->where('user_id', $user->getKey())
            ->where('id', '!=', $request->session()->getId())
            ->delete();

        return (new MeResource($user->load('memberships.tenant')))->response();
    }
}