<?php

namespace AgenticActions\OAuth;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Laravel\Passport\AccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * On a package MCP route with OAuth on, after authentication: a Passport token whose client the person never connected
 * through the package's consent, or whose connection does not count on this URL (a connection for every tenant on a
 * tenant's path, one tenant's connection on another's path, or on the base path while it takes no tenant argument),
 * answers 401, which Discovery marks invalid_token, so the client signs in again. Every other credential passes
 * untouched.
 *
 * @internal
 */
final class RequireConnection
{
    /**
     * The request attribute Discovery reads to add error="invalid_token" to the challenge.
     */
    public const REFUSED = 'agentic-actions.no-connection';

    /**
     * Refuse a Passport token without a connection that counts here; pass anything else.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $person = $request->user();
        $token = $person !== null && method_exists($person, 'currentAccessToken') ? $person->currentAccessToken() : null;

        if (! $token instanceof AccessToken) {
            return $next($request);
        }

        $route = $request->route();

        if ($person instanceof Model && $route instanceof Route && McpConnection::of($token, $person)?->countsOn($route) === true) {
            return $next($request);
        }

        $request->attributes->set(self::REFUSED, true);

        return new JsonResponse(['message' => 'Unauthenticated.'], 401);
    }
}
