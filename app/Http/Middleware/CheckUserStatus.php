<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class CheckUserStatus
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->status !== 'active') {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'حسابك غير مفعل أو موقوف حالياً.',
                ], 403);
            }

            Auth::logout();
            return redirect()->route('login')->with('error', 'حسابك غير مفعل أو موقوف حالياً.');
        }

        return $next($request);
    }
}
