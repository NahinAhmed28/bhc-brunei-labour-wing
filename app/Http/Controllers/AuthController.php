<?php

namespace App\Http\Controllers;

use App\Models\LoginAttempt;
use App\Services\AuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function show(): View
    {
        return view('auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $ok = Auth::attempt($credentials, $request->boolean('remember'));
        $user = Auth::user();
        $canLogin = $ok && $user->is_active && (! $user->isPortalUser() || $user->canAccessPortal());
        LoginAttempt::create(['email' => $credentials['email'], 'successful' => $canLogin, 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        if (! $ok) {
            throw ValidationException::withMessages(['email' => 'The supplied credentials are invalid.']);
        }
        if (! $canLogin) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            throw ValidationException::withMessages(['email' => $user->isPortalUser() ? ($user->isCompany() ? 'Company portal logins are no longer available.' : 'This account or its agency is inactive.') : 'This account is inactive.']);
        }
        $request->session()->regenerate();
        Auth::user()->update(['last_login_at' => now()]);
        AuditService::record('login', 'authentication', Auth::id());

        if ($user->isPortalUser()) {
            $request->session()->forget('url.intended');

            return redirect()->route('portal.dashboard');
        }

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        AuditService::record('logout', 'authentication', Auth::id());
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
