<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\MeResource;
use App\Services\TeamInvitationAcceptance;
use App\Support\PasswordRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class InvitationController extends Controller
{
    public function __construct(private readonly TeamInvitationAcceptance $acceptance)
    {
    }

    public function show(string $token): JsonResponse
    {
        $invitation = $this->acceptance->lookup($token);

        if ($invitation === null) {
            return $this->notFound();
        }

        return response()->json(['data' => $this->acceptance->preview($invitation)]);
    }

    public function accept(Request $request, string $token): JsonResponse
    {
        $invitation = $this->acceptance->lookup($token);

        if ($invitation === null) {
            return $this->notFound();
        }

        $current = $request->user('sanctum');

        if ($current === null && ! $request->hasSession()) {
            return response()->json([
                'message' => "Cette requête n'est pas autorisée.",
                'code' => 'stateful_required',
            ], 400);
        }

        // Les états du lien (utilisé, expiré, annulé, mauvais compte) passent avant la validation des champs.
        $this->acceptance->assertAcceptable($invitation, $current);

        $account = null;

        if ($current === null) {
            $name = $request->input('name');

            $request->merge(['name' => is_string($name) ? preg_replace('/\s+/u', ' ', trim($name)) : $name]);

            $account = $request->validate([
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'password' => PasswordRules::rules(),
            ], [
                'name.required' => 'Indiquez votre nom complet.',
                'name.string' => "Votre nom n'est pas valide.",
                'name.min' => 'Votre nom doit contenir au moins 2 caractères.',
                'name.max' => 'Votre nom ne peut pas dépasser 120 caractères.',
                ...PasswordRules::messages(),
            ]);
        }

        $result = $this->acceptance->accept($token, $current, $account);

        if ($result['created']) {
            Auth::guard('web')->login($result['user']);
            $request->session()->regenerate();
            $result['user']->forceFill(['last_login_at' => now()])->saveQuietly();
        }

        return response()->json([
            'data' => [
                'tenant_id' => $result['tenant']->id,
                'me' => (new MeResource($result['user']->load('memberships.tenant')))->resolve(),
            ],
        ]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'message' => "Ce lien d'invitation n'est pas valide.",
            'code' => 'invitation_not_found',
        ], 404);
    }
}