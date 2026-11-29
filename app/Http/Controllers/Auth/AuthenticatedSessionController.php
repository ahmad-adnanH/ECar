<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $user = Auth::user();

        if ($user && $user->status !== 'active') {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('error', 'حسابك غير مفعل أو موقوف حالياً.');
        }

        $request->session()->regenerate();

        $isAdminOrStaff = $user && (
            ((int) $user->getRawOriginal('is_admin') >= 1) ||
            in_array($user->email, ['admin@ecar.com', 'ecarsy2030@gmail.com']) ||
            (method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['super-admin', 'station-manager', 'support-staff'])) ||
            (method_exists($user, 'roles') && $user->roles()->where('name', '!=', 'ev-user')->exists())
        );

        return $isAdminOrStaff
            ? redirect()->intended(route('dashboard', absolute: false))
            : redirect()->route('user.portal');
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
