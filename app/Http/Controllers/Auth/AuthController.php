<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\LmsBrowserSession;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function logout(Request $request, LmsBrowserSession $browser): RedirectResponse|View
    {
        // Spec §5: logging out of Marketplace also ends the Empower LMS session in this browser.
        // The LMS only ends it when given the session ID from the sign-in (see LmsBrowserSession).
        $lmsLogoutUrl = $browser->logoutUrl($request);

        if ($user = $request->user()) {
            ActivityLog::record('auth.logout', 'Signed out', user: $user);
        }

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($lmsLogoutUrl !== null) {
            $browser->forget();

            return view('auth.lms-logout', ['logoutUrl' => $lmsLogoutUrl]);
        }

        return redirect()->route('home');
    }
}
