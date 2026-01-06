<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Test Authentication Middleware.
 *
 * When AUTH_ENABLED=false, this middleware allows requests with X-Test-User-ID header.
 * ONLY allowed in testing/local environments.
 *
 * @see Requirements 8.7, 8.8
 */
class TestAuthMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // If auth is enabled, skip this middleware
        if (config('auth.enabled') !== false) {
            return $next($request);
        }

        // Only allow in testing/local environments
        if (! in_array(app()->environment(), ['testing', 'local'], true)) {
            return $next($request);
        }

        // Check for X-Test-User-ID header
        $testUserId = $request->header('X-Test-User-ID');

        if ($testUserId !== null) {
            /** @var User|null $user */
            $user = User::query()->find((int) $testUserId);

            if ($user !== null) {
                // Set the user as authenticated
                auth()->guard()->setUser($user);
            }
        }

        return $next($request);
    }
}
