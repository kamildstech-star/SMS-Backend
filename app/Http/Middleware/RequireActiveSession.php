<?php

namespace App\Http\Middleware;

use App\Domain\Access\Sessions;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class RequireActiveSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');
        if (! $request->hasSession() || ! ($user instanceof User)) {
            abort(401, 'Please sign in to continue.');
        }
        if (! $user->is_active || $request->session()->get(Sessions::EPOCH_KEY) !== $user->session_epoch) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            abort(401, 'Your session ended. Please sign in again.');
        }

        return $next($request);
    }
}
