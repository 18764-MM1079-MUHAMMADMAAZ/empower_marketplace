<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out anyone whose practice's account was suspended or set inactive while they were already
 * signed in. Checked on full page loads (GET) only, like RequirePasswordChange, so Livewire requests
 * and the LMS sign-out keep working; the login forms refuse them at sign-in.
 */
class EnsureAccountIsUsable
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $request->isMethod('GET') || $request->routeIs('oidc.*') || str_starts_with($request->path(), 'livewire')) {
            return $next($request);
        }

        if (($message = $user->accountBlockMessage()) === null) {
            return $next($request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->with('toast', $message)->with('toast_type', 'error');
    }
}
