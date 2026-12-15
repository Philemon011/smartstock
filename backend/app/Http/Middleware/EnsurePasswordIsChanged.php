<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordIsChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password) {
            return response()->json([
                'message' => 'Vous devez d\'abord choisir un nouveau mot de passe.',
                'code' => 'password_change_required',
            ], 403);
        }

        return $next($request);
    }
}