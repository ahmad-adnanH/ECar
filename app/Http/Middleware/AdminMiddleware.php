<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $isAuthorizedAdmin = $user && (
            ((int) $user->getRawOriginal('is_admin') >= 1) ||
            in_array($user->email, ['admin@ecar.com', 'ecarsy2030@gmail.com']) ||
            (method_exists($user, 'hasAnyRole') && $user->hasAnyRole(['super-admin', 'station-manager', 'support-staff'])) ||
            (method_exists($user, 'roles') && $user->roles()->where('name', '!=', 'ev-user')->exists())
        );

        if ($isAuthorizedAdmin) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بالوصول إلى مسارات الإدارة.',
                'errors'  => [],
            ], 403);
        }

        abort(403, 'غير مصرح لك بالدخول لهذه الصفحة، هذه الصلاحية للأدمن فقط.');
    }
}
