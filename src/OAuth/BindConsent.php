<?php

namespace AgenticActions\OAuth;

use AgenticActions\Mcp\McpMount;
use AgenticActions\Mcp\TenantArgument;
use AgenticActions\Tenancy\Directory;
use AgenticActions\Tenancy\Listing;
use AgenticActions\Tenancy\Tenants;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

/**
 * The package's part of Passport's two authorization routes. For an MCP URL of the package (the RFC 8707 resource), the
 * request shows the consent screen every time, and only for a client and a tenant the package connects; approving it
 * records the connection, after revoking every token and code the client held for the person. While the base path takes a
 * tenant argument, its screen offers every tenant or one of the person's available tenants, read again at approval; a
 * person with none is refused. laravel/mcp's mcp:use
 * scope is taken out of such a request before anything reads it, so no package consent grants it. Any other authorization
 * reaches Passport untouched, unless the person connected that client, which the package then refuses.
 *
 * @upstream The package records the MCP URL a person approves for a client.
 *
 * @internal
 */
final class BindConsent
{
    /**
     * The request attribute Consent::from() reads: array{route: string, tenant: Model|null, choices: list<Listing>|null}.
     */
    public const ATTRIBUTE = 'agentic-actions.resource';

    /**
     * The session entry between the screen and the approval: array{auth_token: string, client_id: string, user:
     * string, tenant_type: string|null, tenant_id: int|string|null, scopes: list<string>, pick: bool}.
     */
    public const SESSION = 'agentic-actions.consent';

    /**
     * The field an approval names its tenant in, when the screen offers a choice: a listing's key, or empty for all.
     */
    public const FIELD = 'tenant';

    /**
     * GET and HEAD run the authorization checks, then send the frame-denying headers; POST runs the approval. Every
     * method but POST reads its parameters from the query, as Passport's authorization server does.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $person = $request->user(config('passport.guard'));
        $client = $request->isMethod('POST') ? $request->input('client_id') : $request->query('client_id');

        if (! $person instanceof Model || ! $person instanceof Authenticatable || ! is_string($client) || $client === '') {
            return $next($request);
        }

        if ($request->isMethod('POST')) {
            return $this->approve($request, $next, $person, $client);
        }

        return tap($this->authorize($request, $next, $person, $client), fn (Response $response) => $response->headers->add(['X-Frame-Options' => 'DENY', 'Content-Security-Policy' => "frame-ancestors 'none'"]));
    }

    /**
     * Check an authorization request for a package URL, force the screen and remember what it shows.
     */
    private function authorize(Request $request, Closure $next, Model&Authenticatable $person, string $client): Response
    {
        $path = is_string($resource = $request->query('resource')) ? McpMount::path($resource) : null;

        if ($path === null) {
            $request->session()->forget(self::SESSION);

            return self::connected($person, $client) ? self::refuse() : $next($request);
        }

        // laravel/mcp's scope reaches the app's other MCP servers, so a package consent never grants it: it leaves the
        // query Passport's authorization server reads, the session entry and the connection.
        $scopes = array_values(array_diff(array_filter(explode(' ', is_string($scope = $request->query('scope')) ? $scope : '')), [Registrar::OAUTH_SCOPE]));
        $tenanted = $path[0] === McpMount::TENANT_ROUTE;

        abort_if($request->query('code_challenge_method') !== 'S256' || $scopes === [] || array_diff($scopes, McpMount::scopes($tenanted)) !== [], 400);

        $request->query->set('scope', implode(' ', $scopes));

        $model = app(ClientRepository::class)->find($client);
        $tenant = $tenanted ? McpMount::tenant($path[1]) : null;

        if ($model === null || array_diff((array) $model->getAttribute('grant_types'), ['authorization_code', 'refresh_token']) !== []
            || preg_grep('/[^\x21-\x5B\x5D-\x7E]/', (array) $model->getAttribute('redirect_uris')) !== []) {
            self::refuse();
        }

        if ($tenanted) {
            self::admit($person, $tenant);
        }

        $choices = ! $tenanted && TenantArgument::name() !== null ? self::choices($person) : null;
        $request->merge(['prompt' => 'consent']);
        $request->attributes->set(self::ATTRIBUTE, ['route' => $path[0], 'tenant' => $tenant, 'choices' => $choices]);
        $response = $next($request);

        if ($response->getStatusCode() === 200 && is_string($token = $request->session()->get('authToken'))) {
            $request->session()->put(self::SESSION, ['auth_token' => $token, 'client_id' => $client, 'user' => self::key($person), 'tenant_type' => $tenant?->getMorphClass(), 'tenant_id' => $tenant?->getKey(), 'scopes' => $scopes, 'pick' => $choices !== null]);
        }

        return $response;
    }

    /**
     * Record the connection an approval matching the screen grants, in one transaction with Passport's code. The
     * approval matches only while Passport still holds the screen's token, so a denied screen's Allow changes nothing.
     */
    private function approve(Request $request, Closure $next, Model&Authenticatable $person, string $client): Response
    {
        $entry = $request->session()->pull(self::SESSION);
        $token = $request->input('auth_token');

        if (! is_array($entry) || ! is_string($token) || ! hash_equals((string) $entry['auth_token'], $token) || $request->session()->get('authToken') !== $token || $entry['client_id'] !== $client || $entry['user'] !== self::key($person)) {
            return is_array($entry) || self::connected($person, $client) ? self::refuse() : $next($request);
        }

        // The tenant the screen offered is read again now, before anything is revoked or issued.
        if (($entry['pick'] ?? false) === true) {
            $chosen = self::chosen($request->input(self::FIELD), self::choices($person));
            [$entry['tenant_type'], $entry['tenant_id']] = [$chosen?->tenant->getMorphClass(), $chosen?->tenant->getKey()];
        }

        try {
            return (new McpConnection)->getConnection()->transaction(function () use ($request, $next, $person, $client, $entry): Response {
                $connection = McpConnection::for($person)->where('client_id', $client)->lockForUpdate()->first()
                    ?? (new McpConnection(['client_id' => $client]))->user()->associate($person);
                $connection->revokeTokens();
                $response = $next($request);
                parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

                if ($response->isRedirection() && isset($query['code'])) {
                    $connection->forceFill(['tenant_type' => $entry['tenant_type'], 'tenant_id' => $entry['tenant_id'], 'scopes' => $entry['scopes']])->save();
                }

                return $response;
            });
        } catch (QueryException) {
            self::refuse();
        }
    }

    /**
     * Refuse a tenant path's screen to a person who may not connect its tenant: an unknown tenant and one the person is
     * not in get the same answer, and a tenant the directory lists as unavailable gets its reason.
     */
    private static function admit(Model&Authenticatable $person, ?Model $tenant): void
    {
        abort_if($tenant === null || ! Tenants::member($person, $tenant, null), 403, __('agentic-actions::oauth.not_member'));

        foreach (app(Directory::class)->for($person) as $listing) {
            if (! $listing->available && $listing->tenant->is($tenant)) {
                abort(403, trim(__('agentic-actions::oauth.tenant_unavailable', ['tenant' => $listing->name]).' '.$listing->reason));
            }
        }
    }

    /**
     * The person's tenants the base path's screen offers: those available now. A person with none is refused, since
     * a connection could act in no tenant.
     *
     * @return list<Listing>
     */
    private static function choices(Model&Authenticatable $person): array
    {
        $available = array_values(array_filter(app(Directory::class)->for($person), fn (Listing $listing): bool => $listing->available));

        abort_if($available === [], 403, self::line('no_tenants'));

        return $available;
    }

    /**
     * The tenant an approval chose among those offered now: null for every tenant (an empty or absent field), the one
     * whose key the field holds, or a refusal for anything else, such as a list or a tenant no longer offered.
     *
     * @param  list<Listing>  $offered
     */
    private static function chosen(mixed $value, array $offered): ?Listing
    {
        if ($value === null || $value === '') {
            return null;
        }

        $listing = is_string($value) ? array_values(array_filter($offered, fn (Listing $listing): bool => $listing->key() === $value))[0] ?? null : null;

        abort_if($listing === null, 403, self::line('tenant_gone'));

        return $listing;
    }

    /**
     * A line of the oauth group with the tenant argument and its plural filled in.
     */
    public static function line(string $key): string
    {
        $name = (string) TenantArgument::name();

        return (string) __("agentic-actions::oauth.{$key}", ['argument' => $name, 'plural' => Str::plural($name)]);
    }

    /**
     * Whether the person connected the client. The id goes to the connections table only once Passport finds the
     * client, so an id no client can have reaches no column of Passport's key type.
     */
    private static function connected(Model $person, string $client): bool
    {
        return app(ClientRepository::class)->find($client) !== null && McpConnection::for($person)->where('client_id', $client)->exists();
    }

    /**
     * The person as the session entry names them.
     */
    private static function key(Model $person): string
    {
        return $person->getMorphClass().':'.$person->getKey();
    }

    /**
     * The one answer for every client, tenant and URL the package does not connect.
     */
    private static function refuse(): never
    {
        abort(403, __('agentic-actions::oauth.refused'));
    }
}
