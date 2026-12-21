<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs out anyone who can no longer sign in (their login was turned off, or their practice's
 * account was suspended or set inactive) while they were already signed in. Checked on every
 * request, including the ones a page already open sends to Livewire, so an open page stops
 * working too; only the LMS sign-out is left alone.
 */
class EnsureAccountIsUsable
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $request->routeIs('oidc.*')) {
            return $next($request);
        }

        if (($message = $user->signInBlockMessage()) === null) {
            return $next($request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // A page that was already open: its request is refused, and the browser's reload lands on
        // the home page signed out.
        if (! $request->isMethod('GET') || $request->expectsJson() || str_starts_with($request->path(), 'livewire')) {
            abort(401, $message);
        }

        return redirect()->route('home')->with('toast', $message)->with('toast_type', 'error');
    }
}
