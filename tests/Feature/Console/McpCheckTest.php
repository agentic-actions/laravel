<?php

use AgenticActions\Console\Checks;
use AgenticActions\Console\Finding;
use AgenticActions\Contracts\ListsTenants;
use AgenticActions\Discovery\ActionRegistry;
use AgenticActions\Discovery\Snapshot;
use AgenticActions\Exposure\ClassExposure;
use AgenticActions\Facades\Actions;
use AgenticActions\Mcp\McpMount;
use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Tests\Fixtures\Actions\CreateNote;
use Tests\Fixtures\Actions\PlainNote;
use Tests\Fixtures\Actions\TeamNote;
use Tests\Fixtures\Checks\McpAccount;
use Tests\Fixtures\Checks\McpNamed;
use Tests\Fixtures\Checks\McpRoutes;
use Tests\Fixtures\Checks\Stores\ListStores;
use Tests\Fixtures\Checks\Stores\StoreInSchema;
use Tests\Fixtures\Checks\TenantKeyInSchema;
use Tests\Fixtures\Install\PassportUser;
use Tests\Fixtures\Mcp\Stores\AccountName;
use Tests\Fixtures\Mcp\Stores\StoreDirectory;
use Tests\Fixtures\Mcp\Stores\StorePosts;
use Workbench\App\Models\Team;
use Workbench\App\Models\User;

/*
 * The rows read the final route collection, so each test starts from an empty one and registers the package's MCP
 * routes by hand (McpRoutes), whether or not the mount ran at boot. The user model is on Sanctum's trait, as after
 * php artisan install:api.
 */
beforeEach(function () {
    app('router')->setRoutes(new RouteCollection);

    config(['auth.providers.users.model' => User::class]);
});

afterEach(function () {
    File::delete(Snapshot::path());
});

/**
 * The findings of these rows for exactly these classes, as [level, row, message] triples. The registry is rebuilt from
 * the same classes, since McpMount::unmounted() reads it.
 *
 * @param  list<class-string>  $classes
 * @return list<array{0: string, 1: string, 2: string}>
 */
function mcpFindings(array $classes, string ...$rows): array
{
    config(['agentic-actions.discovery.paths' => [], 'agentic-actions.discovery.classes' => $classes]);

    ClassExposure::flush();
    app()->forgetInstance(ActionRegistry::class);

    return array_values(array_map(
        fn (Finding $finding): array => [$finding->level, $finding->row, $finding->message],
        array_filter(app(Checks::class)->run(), fn (Finding $finding): bool => in_array($finding->row, $rows, true)),
    ));
}

describe('abilities', function () {
    it('fails two effects that share an ability', function () {
        config(['agentic-actions.abilities.destructive' => 'actions:write']);

        expect(mcpFindings([CreateNote::class], 'Abilities'))->toBe([
            ['fail', 'Abilities', 'Two effects share the token ability [actions:write] in agentic-actions.abilities, so a token for one reaches the other. Give each effect its own ability.'],
        ]);
    });

    it('fails an ability of * or mcp:use', function () {
        config(['agentic-actions.abilities.read' => '*', 'agentic-actions.abilities.external' => 'mcp:use']);

        expect(mcpFindings([CreateNote::class], 'Abilities'))->toBe([
            ['fail', 'Abilities', 'The ability for read is [*], which the package does not accept: * never counts inside MCP, and mcp:use is the MCP OAuth scope. Use a name of your own, such as actions:read.'],
            ['fail', 'Abilities', 'The ability for external is [mcp:use], which the package does not accept: * never counts inside MCP, and mcp:use is the MCP OAuth scope. Use a name of your own, such as actions:external.'],
        ]);
    });

    // PlainNote allows no MCP: the abilities are read whatever the actions allow.
    it('fails an empty or null tenant prefix', function (?string $prefix) {
        config(['agentic-actions.abilities.tenant' => $prefix]);

        expect(mcpFindings([PlainNote::class], 'Abilities'))->toBe([
            ['fail', 'Abilities', 'agentic-actions.abilities.tenant is empty, so no token can be bound to one tenant and every tenant:… ability is ignored. Set it back to tenant: or another prefix of your own.'],
        ]);
    })->with(['empty' => '', 'null' => null]);

    it('fails an effect ability that starts with the tenant prefix', function () {
        config(['agentic-actions.abilities.write' => 'tenant:write']);

        expect(mcpFindings([CreateNote::class], 'Abilities'))->toBe([
            ['fail', 'Abilities', 'The ability for write is [tenant:write], which starts with the tenant prefix [tenant:] and would read as a tenant binding. Use a name of your own, such as actions:write.'],
        ]);
    });
});

describe('the MCP guard', function () {
    it('warns for an action naming mcp: true while no guard is configured, and stays silent for a bare #[Expose]', function () {
        config(['agentic-actions.mcp.middleware' => ['auth:api', 'throttle:agentic-actions-mcp']]);

        expect(mcpFindings([McpNamed::class, CreateNote::class], 'MCP guard'))->toBe([
            ['warn', 'MCP guard', McpNamed::class.' names mcp: true, but agentic-actions.mcp.middleware names no guard that auth.guards defines, so MCP is not mounted. Add auth:{guard} for a token guard (auth:sanctum after php artisan install:api).'],
        ]);
    });

    it('stays silent for mcp: true with a configured guard, or with MCP off', function () {
        $configured = mcpFindings([McpNamed::class], 'MCP guard');

        config(['agentic-actions.mcp.middleware' => [], 'agentic-actions.surfaces.mcp' => false]);

        expect($configured)->toBe([])
            ->and(mcpFindings([McpNamed::class], 'MCP guard'))->toBe([]);
    });

    it('fails a guard with the session driver, named or the default', function (string $middleware) {
        config(['agentic-actions.mcp.middleware' => [$middleware]]);

        expect(mcpFindings([CreateNote::class], 'MCP guard'))->toBe([
            ['fail', 'MCP guard', 'The MCP guard [web] uses the session driver. MCP clients send tokens, and inside MCP a session grants nothing: name a token guard in agentic-actions.mcp.middleware.'],
        ]);
    })->with(['auth:web', 'auth']);

    it('warns for a Sanctum guard whose user model uses no HasApiTokens trait, and stays silent with MCP off', function () {
        config(['auth.providers.users.model' => AuthUser::class]);

        $warned = mcpFindings([CreateNote::class], 'MCP guard');

        config(['agentic-actions.surfaces.mcp' => false]);

        expect($warned)->toBe([
            ['warn', 'MCP guard', 'The MCP guard [sanctum] reads Sanctum tokens, but its user model does not use Sanctum\'s HasApiTokens, so no token signs anyone in. Add this line inside '.AuthUser::class.': use \Laravel\Sanctum\HasApiTokens;'],
        ])->and(mcpFindings([CreateNote::class], 'MCP guard'))->toBe([]);
    });

    it('warns once for a Passport guard, alone or beside Sanctum, whose user model uses no HasApiTokens trait', function (string $middleware, string $guard, string $package) {
        config([
            'auth.guards.api' => ['driver' => 'passport', 'provider' => 'users'],
            'auth.providers.users.model' => AuthUser::class,
            'agentic-actions.mcp.middleware' => [$middleware, 'throttle:agentic-actions-mcp'],
        ]);

        expect(mcpFindings([CreateNote::class], 'MCP guard'))->toBe([
            ['warn', 'MCP guard', "The MCP guard [{$guard}] reads {$package} tokens, but its user model does not use {$package}'s HasApiTokens, so no token signs anyone in. Add this line inside ".AuthUser::class.": use \\Laravel\\{$package}\\HasApiTokens;"],
        ]);
    })->with([
        'Passport alone' => ['auth:api', 'api', 'Passport'],
        'Passport beside Sanctum' => ['auth:sanctum,api', 'sanctum', 'Sanctum'],
    ]);

    it('passes the documented token setups: Sanctum\'s trait for Sanctum alone or beside Passport, Passport\'s for Passport alone', function (string $model, string $middleware) {
        if ($model === PassportUser::class) {
            $this->skipUnlessPassport();
        }

        config([
            'auth.guards.api' => ['driver' => 'passport', 'provider' => 'users'],
            'auth.providers.users.model' => $model,
            'agentic-actions.mcp.middleware' => [$middleware, 'throttle:agentic-actions-mcp'],
        ]);

        expect(mcpFindings([CreateNote::class], 'MCP guard'))->toBe([]);
    })->with([
        'Sanctum alone' => [User::class, 'auth:sanctum'],
        'Sanctum and Passport' => [User::class, 'auth:sanctum,api'],
        'Passport alone' => [PassportUser::class, 'auth:api'],
    ]);
});

describe('the MCP route', function () {
    it('passes the package\'s own routes, the GET and DELETE routes beside the marked POST route included', function () {
        McpRoutes::mount('mcp/actions');

        expect(Route::getRoutes()->getRoutes())->toHaveCount(3)
            ->and(mcpFindings([CreateNote::class], 'MCP route'))->toBe([]);
    });

    it('fails a route an app registers at mcp.path itself', function (string $method, string $methods) {
        Route::{$method}('mcp/actions', fn () => 'mine');

        expect(mcpFindings([CreateNote::class], 'MCP route'))->toBe([
            ['fail', 'MCP route', "The route [{$methods} mcp/actions] is not the package's MCP server, so the package did not mount there. Move that route, or set agentic-actions.mcp.path (or tenant_path)."],
        ]);
    })->with(['a POST route' => ['post', 'POST'], 'a GET page' => ['get', 'GET|HEAD']]);

    it('warns when nothing answers POST at a path that should mount', function () {
        expect(mcpFindings([CreateNote::class], 'MCP route'))->toBe([
            ['warn', 'MCP route', 'Nothing answers POST [mcp/actions]. After changing MCP settings, run php artisan route:cache again and reload PHP-FPM.'],
        ]);
    });

    it('reads nothing at a path that does not mount', function (array $settings) {
        Route::post('mcp/actions', fn () => 'mine');

        config($settings);

        expect(mcpFindings([CreateNote::class], 'MCP route'))->toBe([]);
    })->with([
        'MCP off' => [['agentic-actions.surfaces.mcp' => false]],
        'a null path' => [['agentic-actions.mcp.path' => null]],
        'no guard' => [['agentic-actions.mcp.middleware' => []]],
    ]);

    it('fails a tenant path without the tenant parameter', function () {
        $this->useTeamTenancy();
        config(['agentic-actions.mcp.tenant_path' => 'mcp/t/{tenant}']);
        McpRoutes::mount('mcp/actions');

        expect(mcpFindings([TeamNote::class, McpAccount::class], 'MCP route'))->toBe([
            ['fail', 'MCP route', 'agentic-actions.mcp.tenant_path [mcp/t/{tenant}] must contain {team}, the tenant route parameter.'],
        ]);
    });

    it('warns for each tenant-scoped MCP action while the tenant path is null', function () {
        $this->useTeamTenancy();
        McpRoutes::mount('mcp/actions');

        expect(mcpFindings([TeamNote::class, McpAccount::class], 'MCP route'))->toBe([
            ['warn', 'MCP route', TeamNote::class.' is tenant-scoped and allows MCP, but agentic-actions.mcp.tenant_path is null, so no MCP client can reach it. Set a tenant path such as mcp/t/{team}.'],
        ]);
    });

    it('checks the tenant path as it checks the base path', function () {
        $this->useTeamTenancy();
        config(['agentic-actions.mcp.tenant_path' => 'mcp/t/{team}']);
        McpRoutes::mount('mcp/actions');

        $missing = mcpFindings([TeamNote::class, McpAccount::class], 'MCP route');

        McpRoutes::mount('mcp/t/{team}', McpMount::TENANT_ROUTE);

        expect($missing)->toBe([
            ['warn', 'MCP route', 'Nothing answers POST [mcp/t/{team}]. After changing MCP settings, run php artisan route:cache again and reload PHP-FPM.'],
        ])->and(mcpFindings([TeamNote::class, McpAccount::class], 'MCP route'))->toBe([]);
    });
});

describe('the base path on its own host', function () {
    beforeEach(function () {
        config(['agentic-actions.mcp.url' => 'https://mcp.example.com', 'agentic-actions.mcp.path' => 'mcp']);
    });

    it('passes the package\'s routes bound to the host of mcp.url, beside an app route bound to another host', function () {
        Route::domain('localhost')->post('mcp', fn () => 'mine');
        McpRoutes::mount('mcp', domain: 'mcp.example.com');

        expect(mcpFindings([CreateNote::class], 'MCP route', 'MCP URL'))->toBe([]);
    });

    it('fails an app route that answers on every host, naming it and the fix', function () {
        Route::post('mcp', fn () => 'mine')->name('assistant');

        expect(mcpFindings([CreateNote::class], 'MCP route'))->toBe([
            ['fail', 'MCP route', 'The route [POST mcp] (assistant) answers on every host, so it holds [mcp] on mcp.example.com and the package did not mount there. Bind it to your app\'s host with Route::domain(), or move it.'],
        ]);
    });

    it('fails an app route bound to the host of mcp.url as it fails one at the path', function () {
        Route::domain('mcp.example.com')->post('mcp', fn () => 'mine');

        expect(mcpFindings([CreateNote::class], 'MCP route'))->toBe([
            ['fail', 'MCP route', "The route [POST mcp.example.com/mcp] is not the package's MCP server, so the package did not mount there. Move that route, or set agentic-actions.mcp.path (or tenant_path)."],
        ]);
    });

    it('warns when only an app route on another host, or the package\'s route cached for another host, is there', function (?string $domain, bool $package) {
        if ($package) {
            McpRoutes::mount('mcp', domain: $domain);
        } else {
            Route::domain((string) $domain)->post('mcp', fn () => 'mine');
        }

        expect(mcpFindings([CreateNote::class], 'MCP route'))->toBe([
            ['warn', 'MCP route', 'Nothing answers POST [mcp] on mcp.example.com. After changing MCP settings, run php artisan route:cache again and reload PHP-FPM.'],
        ]);
    })->with([
        'an app route on the app\'s host' => ['localhost', false],
        'the package\'s route on every host' => [null, true],
        'the package\'s route on an older host' => ['old.example.com', true],
    ]);

    it('fails an mcp.url that is not an absolute http(s) origin, and checks no route at the base path', function (string $url) {
        config(['agentic-actions.mcp.url' => $url]);

        expect(mcpFindings([CreateNote::class], 'MCP URL', 'MCP route'))->toBe([
            ['fail', 'MCP URL', "agentic-actions.mcp.url [{$url}] must be an absolute http(s) origin, a scheme and a host with no path, query or fragment, such as https://mcp.example.com."],
        ]);
    })->with([
        'no scheme' => 'mcp.example.com',
        'another scheme' => 'ftp://mcp.example.com',
        'a path' => 'https://mcp.example.com/mcp',
        'a query' => 'https://mcp.example.com/?x=1',
        'a fragment' => 'https://mcp.example.com#top',
        'credentials' => 'https://user:secret@mcp.example.com',
        'a space' => 'https://mcp example.com',
    ]);

    it('passes an origin with a trailing slash, capitals or a port', function (string $url) {
        config(['agentic-actions.mcp.url' => $url]);
        McpRoutes::mount('mcp', domain: 'mcp.example.com');

        expect(mcpFindings([CreateNote::class], 'MCP URL', 'MCP route'))->toBe([]);
    })->with(['https://mcp.example.com/', 'https://MCP.example.com:8443']);

    it('warns for plain http outside the local and testing environments', function () {
        config(['agentic-actions.mcp.url' => 'http://mcp.example.com']);
        McpRoutes::mount('mcp', domain: 'mcp.example.com');

        $testing = mcpFindings([CreateNote::class], 'MCP URL');

        $this->app['env'] = 'production';

        expect($testing)->toBe([])
            ->and(mcpFindings([CreateNote::class], 'MCP URL'))->toBe([
                ['warn', 'MCP URL', 'agentic-actions.mcp.url [http://mcp.example.com] is plain http, so MCP tokens cross the network readable. Serve the base path over https.'],
            ]);
    });
});

describe('token routes', function () {
    it('warns about a route on the MCP guard that checks no ability', function () {
        McpRoutes::mount('mcp/actions');
        Route::middleware('auth:sanctum')->get('api/user', fn () => 'me');

        expect(mcpFindings([CreateNote::class], 'Token routes'))->toBe([
            ['warn', 'Token routes', 'The route [GET|HEAD api/user] authenticates with the MCP guard [sanctum] and checks no ability, so an MCP token reaches it too. Add abilities:… middleware, or move it off that guard.'],
        ]);
    });

    it('passes a route that checks an ability, by alias, by an unresolved name or through its group', function () {
        app('router')->aliasMiddleware('ability', CheckForAnyAbility::class);

        Route::middleware(['auth:sanctum', 'ability:profile:read'])->get('api/user', fn () => 'me');
        Route::middleware(['auth:sanctum', 'abilities:profile:read'])->get('api/me', fn () => 'me');
        Route::middleware('abilities:profile:read')->group(fn () => Route::middleware('auth:sanctum')->get('api/profile', fn () => 'me'));

        expect(mcpFindings([CreateNote::class], 'Token routes'))->toBe([]);
    });

    it('leaves out other guards, the package\'s routes and the action routes', function () {
        McpRoutes::mount('mcp/actions');
        Route::middleware('auth')->get('dashboard', fn () => 'home');
        Route::middleware('auth:sanctum')->prefix('api/actions')->group(fn () => $this->generatedRoute(CreateNote::class));
        Route::middleware('auth:sanctum')->post('api/notes', CreateNote::class);

        expect(mcpFindings([CreateNote::class], 'Token routes'))->toBe([]);
    });

    it('leaves out the change feed and the tables\' refresh, which refuse a token themselves', function () {
        McpRoutes::mount('mcp/actions');
        $this->mountRoutes(fn () => Route::middleware('auth:sanctum')->prefix('api')->name('api.')->group(fn () => Actions::routes()));

        expect(Route::getRoutes()->getByName('api.actions._views'))->not->toBeNull()
            ->and(mcpFindings([CreateNote::class], 'Token routes'))->toBe([]);
    });

    it('leaves a session MCP guard to the MCP guard row', function () {
        config(['agentic-actions.mcp.middleware' => ['auth:web']]);
        Route::middleware('auth')->get('dashboard', fn () => 'home');

        expect(mcpFindings([CreateNote::class], 'MCP guard', 'Token routes'))->toBe([
            ['fail', 'MCP guard', 'The MCP guard [web] uses the session driver. MCP clients send tokens, and inside MCP a session grants nothing: name a token guard in agentic-actions.mcp.middleware.'],
        ]);
    });
});

it('reports nothing about MCP when no action allows it', function () {
    Route::post('mcp/actions', fn () => 'mine');
    Route::middleware('auth:sanctum')->get('api/user', fn () => 'me');

    config(['agentic-actions.mcp.middleware' => ['auth:web']]);

    expect(mcpFindings([PlainNote::class, TenantKeyInSchema::class], 'MCP guard', 'MCP route', 'Token routes'))->toBe([]);
});

describe('the tenant argument', function () {
    beforeEach(function () {
        config(['agentic-actions.tenant.model' => Team::class, 'agentic-actions.mcp.tenant_argument' => 'store', 'agentic-actions.tenant.directory' => StoreDirectory::class]);
    });

    it('passes a tenant model, a directory, and actions that leave the argument and the list tool free', function () {
        expect(mcpFindings([StorePosts::class, AccountName::class], 'MCP tenant argument'))->toBe([]);
    });

    it('fails an argument without a tenant model, a directory, or a directory that lists tenants', function (array $config, string $message) {
        config($config);

        expect(mcpFindings([StorePosts::class], 'MCP tenant argument'))->toBe([['fail', 'MCP tenant argument', $message]]);
    })->with([
        'a name a schema cannot take' => [['agentic-actions.mcp.tenant_argument' => 'Store Name'], 'agentic-actions.mcp.tenant_argument must be a lowercase name of letters, digits and underscores, such as store.'],
        'no tenant model' => [['agentic-actions.tenant.model' => null], 'agentic-actions.mcp.tenant_argument [store] is set, but agentic-actions.tenant.model is null, so no action is tenant-scoped. Set the tenant model, or remove the argument.'],
        'no directory' => [['agentic-actions.tenant.directory' => null], 'agentic-actions.mcp.tenant_argument [store] is set, but agentic-actions.tenant.directory is null, so the base MCP path cannot list a person\'s tenants and serves no tenant-scoped action. Name a class that implements '.ListsTenants::class.'.'],
        'a directory that lists nothing' => [['agentic-actions.tenant.directory' => StorePosts::class], 'agentic-actions.tenant.directory ['.StorePosts::class.'] must be a class that implements '.ListsTenants::class.'.'],
    ]);

    it('fails an action named like the list tool, and a tenant-scoped one with a field named like the argument', function () {
        expect(mcpFindings([StorePosts::class, ListStores::class, StoreInSchema::class], 'MCP tenant argument'))->toBe([
            ['fail', 'MCP tenant argument', ListStores::class.' is named [list-stores], the tool the base MCP path lists the tenants with, so MCP clients reach only one of them. Rename the action, or the argument.'],
            ['fail', 'MCP tenant argument', StoreInSchema::class.' has an input field [store], the name the base MCP path gives the tenant argument, so it is not available there. Rename the field, or the argument.'],
        ]);
    });

    it('reads nothing while the argument is unset', function () {
        config(['agentic-actions.mcp.tenant_argument' => null]);

        expect(mcpFindings([StorePosts::class, ListStores::class, StoreInSchema::class], 'MCP tenant argument'))->toBe([]);
    });

    it('counts a tenant-scoped action as reachable on the base path, with the tenant path null', function () {
        McpRoutes::mount('mcp/actions');

        expect(mcpFindings([StorePosts::class, AccountName::class], 'MCP route'))->toBe([]);
    });

    it('still warns for a tenant-scoped action while the argument is set but no directory serves it on the base path', function () {
        $this->useTeamTenancy();
        config(['agentic-actions.tenant.directory' => null]);
        McpRoutes::mount('mcp/actions');

        expect(mcpFindings([TeamNote::class, McpAccount::class], 'MCP route'))->toBe([
            ['warn', 'MCP route', TeamNote::class.' is tenant-scoped and allows MCP, but agentic-actions.mcp.tenant_path is null, so no MCP client can reach it. Set a tenant path such as mcp/t/{team}.'],
        ]);
    });
});
