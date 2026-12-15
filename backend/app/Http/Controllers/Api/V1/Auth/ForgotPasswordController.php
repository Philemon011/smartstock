<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Password;
use App\Models\User;

use function Illuminate\Support\defer;

class ForgotPasswordController extends Controller
{
    public function __invoke(ForgotPasswordRequest $request): JsonResponse
    {
        $email = $request->validated('email');

        // Envoi différé : le temps de réponse est identique, que le compte existe ou non.
                // Un compte créé par l'entreprise n'a pas de vraie boîte mail : aucun email ne lui est jamais envoyé.
        $managed = User::query()->where('email', $email)->where('is_managed', true)->exists();

        if (! $managed) {
            defer(fn () => Password::sendResetLink(['email' => $email]));
        }

        return response()->json([
            'message' => "Si un compte existe pour cette adresse, un email pour choisir un nouveau mot de passe vient d'être envoyé.",
        ], 202);
    }
}