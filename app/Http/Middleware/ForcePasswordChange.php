<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Nobody carries on with a password somebody else chose for them.
 *
 * A new or reset account gets a password that was made up by the system and
 * sent by email and WhatsApp, and imported staff used to share one. Until the
 * person has chosen their own, the only things they can reach are the page
 * that asks for it and signing out.
 */
class ForcePasswordChange
{
    /** The routes a person in that state may still use. */
    private const ALLOWED = ['password.force', 'password.force.update', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->force_password_change || $request->routeIs(self::ALLOWED)) {
            return $next($request);
        }

        // The clock-in and similar buttons call in with fetch(): an HTML
        // redirect would reach them as a page they cannot read.
        if ($request->expectsJson()) {
            return response()->json([
                'success' => false,
                'message' => 'Please change your password first. Open the HR portal and choose a new one.',
            ], 423);
        }

        return redirect()->route('password.force');
    }
}
