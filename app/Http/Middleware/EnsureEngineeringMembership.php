<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;

class EnsureEngineeringMembership
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        abort_unless($user instanceof User && ($user->currentAccessToken()->name ?? null) !== 'partner-token', 403);
        return $next($request);
    }
}
