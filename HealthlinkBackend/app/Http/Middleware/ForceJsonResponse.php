<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

// Every /api request is answered as JSON, whatever Accept header the client
// sent. This app is a stateless bearer-token API with no `login` route, so any
// failure that fell back to a redirect — an expired token, a validation error,
// or a file download opened directly in a browser — fataled with
// "Route [login] not defined" instead of returning a usable status.
// Forcing the header makes Sanctum return 401 JSON and validation return 422.
class ForceJsonResponse {
    public function handle(Request $request, Closure $next) {
        $request->headers->set('Accept', 'application/json');
        return $next($request);
    }
}