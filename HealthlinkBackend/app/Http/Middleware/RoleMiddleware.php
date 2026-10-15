<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware {
    public function handle(Request $request, Closure $next, string ...$roles): Response {
        $user = $request->user();
        if (!$user || !$user->is_active) return response()->json(['message' => 'Unauthenticated'], 401);
        $user->loadMissing('role');
        if (!$user->role || !in_array($user->role->slug, $roles, true)) {
            return response()->json(['message' => 'Forbidden: requires role '.implode(',', $roles)], 403);
        }
        return $next($request);
    }
}
