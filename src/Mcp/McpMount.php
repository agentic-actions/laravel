<?php

namespace AgenticActions\Mcp;

use AgenticActions\Discovery\ActionRegistry;
use AgenticActions\Effect;
use AgenticActions\Exposure\Entry;
use AgenticActions\OAuth\BindConsent;
use AgenticActions\OAuth\Discovery;
use AgenticActions\OAuth\RequireConnection;
use AgenticActions\Support\Packages;
use AgenticActions\Support\PackageStatus;
use AgenticActions\Surface;
use AgenticActions\Tenancy\Tenants;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;

/**
 * Where the package's MCP server is mounted, and why a path is not. mount(), actions:check and actions:list all read
 * unmounted(), so they cannot drift apart.
 *
 * @internal
 */
final class McpMount
{
    /**
     * The route name of the server for actions that are not tenant-scoped.
     */
    public const ROUTE = 'agentic-actions.mcp';

    /**
     * The route name of the tenant path.
     */
    public const TENANT_ROUTE = 'agentic-actions.mcp.tenant';

    /**
     * A key in the route's action array that survives route:cache and marks the package's own MCP routes.
     */
    public const MARK = 'agentic_mcp';

    /**
     * Mount each path unmounted() allows and no other route holds yet, then refresh the name lookups.
     */
    public function mount(): void
    {
        if (self::unmounted(false) === null) {
            $this->web((string) config('agentic-actions.mcp.path'), self::ROUTE, [], self::origin());
        }

        if (config('agentic-actions.tenant.model') !== null && self::unmounted(true) === null) {
            $pattern = self::tenantPattern();
            $parameter = (string) config('agentic-actions.tenant.parameter');

            $this->web((string) config('agentic-actions.mcp.tenant_path'), self::TENANT_ROUTE, $pattern === null ? [] : [$parameter => $pattern], null);
        }

        // A name set after the route joined the collection is missing from the lookups when an earlier booted
        // callback already refreshed them, so route() by name needs this.
        Route::getRoutes()->refreshNameLookups();

        // With OAuth on, the package's middleware joins the routes laravel/mcp and Passport registered, and its own
        // MCP routes after their authentication, once. A route cache compiles them with it.
        if (self::oauth() && (Route::has(self::ROUTE) || Route::has(self::TENANT_ROUTE))) {
            foreach ([Discovery::METADATA => Discovery::class, 'passport.authorizations.authorize' => BindConsent::class, 'passport.authorizations.approve' => BindConsent::class, self::ROUTE => RequireConnection::class, self::TENANT_ROUTE => RequireConnection::class] as $name => $middleware) {
                $route = Route::getRoutes()->getByName($name);

                if ($route !== null && ($middleware !== RequireConnection::class || $route->getAction(self::MARK) === true) && ! in_array($middleware, $route->middleware(), true)) {
                    $route->middleware($middleware);
                }
            }
        }
    }

    /**
     * Whether OAuth is on: Passport is installed and a guard mcp.middleware names has the passport driver. Config only,
     * so it holds under route:cache.
     */
    public static function oauth(): bool
    {
        return app(Packages::class)->passport() !== PackageStatus::Missing
            && array_filter(self::guards(), fn (string $guard): bool => config("auth.guards.{$guard}.driver") === 'passport') !== [];
    }

    /**
     * The origin mcp.url names, as scheme://host[:port] in lower case, or null: unset, or not an absolute http(s)
     * origin (a scheme and a host, no credentials, no path beyond "/", no query or fragment).
     */
    public static function origin(): ?string
    {
        $url = config('agentic-actions.mcp.url');

        if (! is_string($url) || $url === '' || str_contains($url, '?') || str_contains($url, '#') || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass']) || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }

        return strtolower($parts['scheme'].'://'.$parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /**
     * Whether a route holds a URI the package would mount at: it has that URI and a method Mcp::web() registers (GET,
     * which answers HEAD, DELETE, POST), and, for a mount bound to an origin, it answers on that origin's host (a route
     * on every host does; Laravel matches in registration order and the package mounts last). For a mount on every
     * host, any route at the URI holds it, whatever its host.
     */
    public static function holds(RoutingRoute $route, string $uri, ?string $origin): bool
    {
        return $route->uri() === $uri
            && array_intersect(['GET', 'HEAD', 'POST', 'DELETE'], $route->methods()) !== []
            && ($origin === null || $route->getDomain() === null || $route->matches(Request::create($origin.'/'.$uri), false));
    }

    /**
     * The package MCP route a URL names, as [route name, tenant segment or null], or null: the URL starts with this
     * app's scheme, host and port or with the mcp.url origin, holds no fragment, and matches the base or the tenant
     * route, the host of a route bound to one included. A query is ignored. Never queries.
     *
     * @return array{0: string, 1: string|null}|null
     */
    public static function path(string $url): ?array
    {
        $origins = array_filter([rtrim(url('/'), '/'), self::origin()]);

        if (array_filter($origins, fn (string $origin): bool => str_starts_with($url, $origin.'/')) === [] || str_contains($url, '#')) {
            return null;
        }

        $request = Request::create($url, 'POST');

        foreach ([self::ROUTE, self::TENANT_ROUTE] as $name) {
            $route = Route::getRoutes()->getByName($name);

            if ($route !== null && $route->matches($request)) {
                $segment = $name === self::TENANT_ROUTE ? (clone $route)->bind($request)->parameter((string) config('agentic-actions.tenant.parameter')) : null;

                return [$name, is_string($segment) ? $segment : null];
            }
        }

        return null;
    }

    /**
     * The abilities the actions a path serves need, as scopes, in the order of Effect's cases, each when served.
     *
     * @return list<string>
     */
    public static function scopes(bool $tenantScoped): array
    {
        $served = array_filter(app(ActionRegistry::class)->on(Surface::Mcp), fn (Entry $entry): bool => self::servedOn($entry, $tenantScoped));

        // A Destructive or External action is served only behind a confirmation of each call, so its ability is a scope.
        $effects = array_filter(Effect::cases(), fn (Effect $effect): bool => in_array($effect, array_column($served, 'effect'), true));

        return array_values(array_map(fn (Effect $effect): string => (string) config("agentic-actions.abilities.{$effect->value}"), $effects));
    }

    /**
     * Why the path for this scope does not mount, or null when it does. Scope true is the tenant path, false the base
     * path; with no tenant model every action is served on the base path.
     */
    public static function unmounted(bool $tenantScoped): ?string
    {
        $tenanted = config('agentic-actions.tenant.model') !== null;
        $key = $tenanted && $tenantScoped ? 'tenant_path' : 'path';
        $path = config("agentic-actions.mcp.{$key}");
        $parameter = (string) config('agentic-actions.tenant.parameter');

        return match (true) {
            ! config('agentic-actions.surfaces.mcp') => 'surfaces.mcp is off',
            self::guard() === null => 'mcp.middleware names no configured guard',
            ! is_string($path) || trim($path, '/') === '' => "agentic-actions.mcp.{$key} is null",
            $key === 'tenant_path' && ! str_contains($path, '{'.$parameter.'}') => "agentic-actions.mcp.tenant_path has no {{$parameter}}",
            $key === 'path' && self::bound() && self::origin() === null => 'agentic-actions.mcp.url is not an absolute http(s) origin',
            ! self::serves($tenanted, $tenantScoped) => 'no action of this scope allows MCP',
            default => null,
        };
    }

    /**
     * The paths that serve the entry, as unmounted()'s scope, the tenant path first: a tenant-scoped action is served on
     * the tenant path, and on the base path too while mcp.tenant_argument is on; every other action on the base path.
     *
     * @return non-empty-list<bool>
     */
    public static function paths(Entry $entry): array
    {
        if (config('agentic-actions.tenant.model') === null) {
            return [false];
        }

        $paths = array_values(array_filter([true, false], fn (bool $tenantPath): bool => self::servedOn($entry, $tenantPath)));

        return $paths === [] ? [false] : $paths;
    }

    /**
     * Why no path serves the entry, or null when one of its paths mounts. When none does, the reason of its last path:
     * the base path's while mcp.tenant_argument serves a tenant-scoped action there, so a tenant path left null on
     * purpose is never the reason.
     *
     * @param  array<int, string|null>|null  $reasons  unmounted() for each scope (0 base, 1 tenant), when already read
     */
    public static function unreachable(Entry $entry, ?array $reasons = null): ?string
    {
        $paths = self::paths($entry);

        foreach ($paths as $tenantPath) {
            if (($reasons === null ? self::unmounted($tenantPath) : $reasons[(int) $tenantPath]) === null) {
                return null;
            }
        }

        $last = $paths[array_key_last($paths)];

        return $reasons === null ? self::unmounted($last) : $reasons[(int) $last];
    }

    /**
     * Whether mcp.never names the action, by its name or its class: MCP then never lists or runs it, whatever its
     * #[Expose] says.
     */
    public static function never(Entry $entry): bool
    {
        $never = config('agentic-actions.mcp.never', []);

        return is_array($never) && array_intersect([$entry->name, ltrim($entry->class, '\\')], array_map(fn (mixed $value): string => is_string($value) ? ltrim($value, '\\') : '', $never)) !== [];
    }

    /**
     * Whether mcp.url is set; an empty string, as an empty environment variable gives, is not.
     */
    public static function bound(): bool
    {
        $url = config('agentic-actions.mcp.url');

        return $url !== null && $url !== '';
    }

    /**
     * Whether a discovered action of this scope allows MCP. Asked last, so a path that cannot mount for another reason
     * (a fresh app without a token guard) never loads the registry at boot.
     */
    private static function serves(bool $tenanted, bool $tenantScoped): bool
    {
        foreach (app(ActionRegistry::class)->on(Surface::Mcp) as $entry) {
            if (self::servedOn($entry, $tenanted && $tenantScoped)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a path serves the entry: without tenancy every action is served on the base path; with it the tenant path serves the
     * tenant-scoped ones and the base path the rest, or all of them while mcp.tenant_argument is on.
     */
    private static function servedOn(Entry $entry, bool $tenantPath): bool
    {
        if (config('agentic-actions.tenant.model') === null) {
            return true;
        }

        return $entry->tenantScoped === $tenantPath || (! $tenantPath && TenantArgument::name() !== null);
    }

    /**
     * The first guard named in mcp.middleware that auth.guards defines, or null.
     */
    public static function guard(): ?string
    {
        foreach (self::guards() as $guard) {
            if (is_array(config("auth.guards.{$guard}"))) {
                return $guard;
            }
        }

        return null;
    }

    /**
     * Every guard an auth middleware in mcp.middleware names; a bare "auth" names the default guard.
     *
     * @return list<string>
     */
    public static function guards(): array
    {
        $guards = [];

        foreach ((array) config('agentic-actions.mcp.middleware', []) as $middleware) {
            if ($middleware === 'auth') {
                $guards[] = (string) config('auth.defaults.guard');
            } elseif (is_string($middleware) && str_starts_with($middleware, 'auth:')) {
                array_push($guards, ...explode(',', substr($middleware, 5)));
            }
        }

        return array_values(array_unique(array_filter($guards, fn (string $guard): bool => $guard !== '')));
    }

    /**
     * The tenant segment's pattern: the configured one, digits for an incrementing route key, or none.
     */
    private static function tenantPattern(): ?string
    {
        $configured = config('agentic-actions.mcp.tenant_pattern');
        $model = config('agentic-actions.tenant.model');

        if (is_string($configured) || ! is_string($model) || ! is_subclass_of($model, Model::class)) {
            return is_string($configured) ? $configured : null;
        }

        $tenant = new $model;

        return $tenant->getIncrementing() && $tenant->getRouteKeyName() === $tenant->getKeyName() ? '[1-9][0-9]*' : null;
    }

    /**
     * The tenant a route segment names, by route key; null when unknown, unreadable by the key column, or untenanted.
     */
    public static function tenant(mixed $segment): ?Model
    {
        $model = config('agentic-actions.tenant.model');

        if ($segment instanceof Model) {
            return is_string($model) && $segment instanceof $model ? $segment : null;
        }

        try {
            return is_string($segment) && $segment !== '' ? Tenants::resolve($segment) : null;
        } catch (QueryException) {
            return null;
        }
    }

    /**
     * The limiter's budget, per person: every token and tenant path of one actor shares it. Laravel's middleware
     * priority runs authentication before the throttle, so the actor is known; the ip is a fallback that never runs.
     */
    public static function limit(Request $request): Limit
    {
        $actor = $request->user();
        $person = match (true) {
            $actor instanceof Model => $actor->getMorphClass().':'.$actor->getKey(),
            $actor !== null => $actor::class.':'.$actor->getAuthIdentifier(),
            default => 'ip:'.$request->ip(),
        };

        return Limit::perMinute((int) config('agentic-actions.mcp.per_minute', 60))->by(hash('sha256', $person));
    }

    /**
     * Mount one path in a group whose where clause and host reach the GET and DELETE routes Mcp::web() adds too, so a
     * segment the pattern refuses answers 404 on every method, and a path bound to an origin answers on its host only.
     *
     * @param  array<string, string>  $where
     */
    private function web(string $path, string $name, array $where, ?string $origin): void
    {
        $uri = trim($path, '/');

        // The mount never replaces a route: Mcp::web() adds GET, DELETE and POST at the path, so a path the app holds
        // for any of them is left alone, and actions:check names the route that holds it.
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (self::holds($route, $uri, $origin)) {
                return;
            }
        }

        $host = $origin === null ? [] : ['domain' => (string) parse_url($origin, PHP_URL_HOST)];

        Route::group(['where' => $where, ...$host], function () use ($uri, $name): void {
            $oauth = self::oauth();
            $route = Mcp::web($uri, ActionsServer::class)
                ->middleware([...($oauth ? [Discovery::class] : []), ...(array) config('agentic-actions.mcp.middleware', [])])
                ->name($name);

            // laravel/mcp also runs its header middleware globally, and only for a route that lists it.
            if ($oauth) {
                $route->withoutMiddleware(AddWwwAuthenticateHeader::class);
            }

            $route->setAction([...$route->getAction(), self::MARK => true]);
        });
    }
}
