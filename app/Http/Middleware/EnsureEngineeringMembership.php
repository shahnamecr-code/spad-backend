<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EnsureEngineeringMembership
{
    public function handle(Request $request, Closure $next, string $requirement = 'member')
    {
        $user = $request->user();
        abort_unless($user instanceof User && ($user->currentAccessToken()->name ?? null) !== 'partner-token', 403);
        if ($requirement === 'member') {
            abort_unless(DB::table('spad_engineering_memberships')->where('user_id', $user->id)->exists(),
                403, 'برای استفاده از ابزارها در پنل معماران و مهندسان ثبت‌نام کنید.');
        }

        return $next($request);
    }
}
