<?php

namespace AgenticActions\OAuth;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Passport\AccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * On a package MCP route with OAuth on, after authentication: a Passport token whose client the person never connected
 * through the package's consent answers 401, which Discovery marks invalid_token, so the client signs in again. Every
 * other credential passes untouched.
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
     * Refuse a Passport token without a connection; pass anything else.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $person = $request->user();
        $token = $person !== null && method_exists($person, 'currentAccessToken') ? $person->currentAccessToken() : null;

        if (! $token instanceof AccessToken) {
            return $next($request);
        }

        if ($person instanceof Model && McpConnection::of($token, $person) !== null) {
            return $next($request);
        }

        $request->attributes->set(self::REFUSED, true);

        return new JsonResponse(['message' => 'Unauthenticated.'], 401);
    }
}
