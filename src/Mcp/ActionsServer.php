<?php

namespace AgenticActions\Mcp;

use AgenticActions\ActionContext;
use AgenticActions\Discovery\ActionRegistry;
use AgenticActions\Discovery\Catalog;
use AgenticActions\Exposure\Entry;
use AgenticActions\Pipeline\Door;
use AgenticActions\Pipeline\OutcomeKind;
use AgenticActions\Runner;
use AgenticActions\Security\TokenCheck;
use AgenticActions\Support\Packages;
use AgenticActions\Surface;
use AgenticActions\Tenancy\Listing;
use AgenticActions\Tenancy\Tenants;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Http\Request;
use Laravel\Mcp\Enums\ErrorCode;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * The package's MCP server. It is built for every request, so its tool list is always this caller's: the actions
 * agents could list, for the authenticated person, inside the URL's tenant when there is one. The tools are built
 * only for the methods that read them: tools/list builds every listed tool, tools/call only the one it names, through
 * the same checks, and every other method (ping, initialize…) touches neither the tenant nor the catalog.
 *
 * @internal
 */
final class ActionsServer extends Server
{
    /**
     * Every tool in one page: a client that pages rebuilds the whole list on each request.
     */
    public int $maxPaginationLength = 100000;

    /**
     * Every tool in one page unless the client asks for fewer.
     */
    public int $defaultPaginationLength = 100000;

    /**
     * The mcp line holding the app's own paragraph after the package's instructions, on every path.
     */
    public const APP_PARAGRAPH = 'mcp.instructions_app';

    /**
     * The caller's locale, read when the server boots.
     */
    private string $locale = '';

    /**
     * The caller's context once a method needed it; false before.
     */
    private ActionContext|false|null $caller = false;

    /**
     * Name the server, write its instructions in the caller's locale, and answer tools/call with CallAction, so an
     * asking action can ask a client that shows forms.
     */
    protected function boot(): void
    {
        $this->addMethod('tools/call', CallAction::class);

        $actor = request()->user();

        // The locale is read before the tenant, so an unknown and a foreign tenant answer in the same language.
        $this->locale = $actor instanceof Authenticatable ? self::locale($actor) : app()->getLocale();

        $this->name = (string) config('app.name');
        $this->version = app(Packages::class)->version('agentic-actions/laravel') ?? '0.3';
        // The app's own paragraph, a line the package does not ship: an app adds it in lang/vendor/agentic-actions.
        $paragraph = (string) trans('agentic-actions::'.self::APP_PARAGRAPH, [], $this->locale);
        $instructions = self::tenantArgument() ? TenantArgument::translate('instructions_tenants', [], $this->locale) : (string) trans('agentic-actions::mcp.instructions', [], $this->locale);
        $this->instructions = trim($instructions.($paragraph === '' || $paragraph === 'agentic-actions::'.self::APP_PARAGRAPH ? '' : "\n\n".$paragraph));
    }

    /**
     * Build this request's tools for the methods that read them, then answer as laravel/mcp does.
     *
     * @upstream The tools are built here, for the method that reads them, rather than when the server boots.
     *
     * @return iterable<JsonRpcResponse>|JsonRpcResponse
     *
     * @throws JsonRpcException
     */
    protected function runMethodHandle(JsonRpcRequest $request, ServerContext $context): iterable|JsonRpcResponse
    {
        self::refuseWrongTypes($request);

        if (! in_array($request->method, ['tools/list', 'tools/call'], true)) {
            return parent::runMethodHandle($request, $context);
        }

        if (self::tenantArgument()) {
            return $this->tenantMethod($request);
        }

        $caller = $this->caller();
        $name = $request->get('name');

        $entries = match (true) {
            $caller === null => [],
            $request->method === 'tools/list' => app(Catalog::class)->forMcp($caller),
            ! is_string($name) => [],
            default => array_filter([app(Catalog::class)->mcpTool($caller, $name)]),
        };

        $this->tools = $caller === null ? [] : array_map(fn (Entry $entry): McpTool => new McpTool($entry, $caller), array_values($entries));

        return parent::runMethodHandle($request, $this->createContext());
    }

    /**
     * Whether this request is on the base path while it serves tenant-scoped actions by an argument.
     */
    private static function tenantArgument(): bool
    {
        return TenantArgument::name() !== null && request()->route()?->getName() === McpMount::ROUTE;
    }

    /**
     * tools/list and tools/call on the base path while it serves tenant-scoped actions: the list is every tool the
     * person may use in some tenant the connection may name, each once, with the list tool; a call to a tenant-scoped
     * tool runs in the tenant its argument names, resolved first, or is answered with the sentence that resolution
     * gave. Every other name is answered as the plain base path answers it.
     *
     * @return iterable<JsonRpcResponse>|JsonRpcResponse
     *
     * @throws JsonRpcException
     */
    private function tenantMethod(JsonRpcRequest $request): iterable|JsonRpcResponse
    {
        $actor = request()->user();
        $this->tools = [];

        if (! config('agentic-actions.surfaces.mcp') || ! $actor instanceof Authenticatable) {
            return parent::runMethodHandle($request, $this->createContext());
        }

        $argument = (string) TenantArgument::name();
        $tenants = TenantArgument::for($actor, $this->locale);
        $account = ActionContext::mcp($actor, null, $this->locale);
        $catalog = app(Catalog::class);
        $grants = app(TokenCheck::class)->capture($account);
        $lists = in_array(config('agentic-actions.abilities.read'), $grants ?? [], true) ? [new TenantsTool($tenants)] : [];

        if ($request->method === 'tools/list') {
            $tools = [];

            // A narrowed connection reaches no account-level action, whatever its grants say.
            foreach ($tenants->narrowed ? [] : $catalog->forMcp($account) as $entry) {
                $tools[$entry->name] = new McpTool($entry, $account);
            }

            $available = $tenants->available();
            $limit = max(1, (int) config('agentic-actions.mcp.list_tenants_limit', 10));

            // Past the limit, every tool the credential's effects allow, checked per call instead.
            $listed = count($available) > $limit
                ? [[$available[0], $catalog->forMcpTenants(ActionContext::mcp($actor, $available[0]->tenant, $this->locale))]]
                : array_map(fn (Listing $listing): array => [$listing, $catalog->forMcp(ActionContext::mcp($actor, $listing->tenant, $this->locale))], $available);

            foreach ($listed as [$listing, $entries]) {
                foreach ($entries as $entry) {
                    $context = ActionContext::mcp($actor, $listing->tenant, $this->locale);

                    if (! isset($tools[$entry->name]) && ! McpTool::advertises($entry, $context, $argument)) {
                        $tools[$entry->name] = new McpTool($entry, $context, $argument);
                    }
                }
            }

            ksort($tools, SORT_STRING);
            $this->tools = [...$lists, ...array_values($tools)];

            return parent::runMethodHandle($request, $this->createContext());
        }

        $name = $request->get('name');
        $candidate = is_string($name) ? self::candidate($name) : null;

        if (! is_string($name)) {
            return parent::runMethodHandle($request, $this->createContext());
        }

        if ($name === TenantArgument::listTool()) {
            $this->tools = $lists;
        } elseif ($candidate === null || ! $candidate->tenantScoped) {
            $entry = $tenants->narrowed ? null : $catalog->mcpTool($account, $name);
            $this->tools = $entry === null ? [] : [new McpTool($entry, $account)];
        } elseif ($grants !== null && ! in_array(config('agentic-actions.abilities.'.$candidate->effect?->value), $grants, true)) {
            // A credential whose abilities reach no such action hears what an unknown tool answers, never a tenant.
            $this->tools = [];
        } else {
            $arguments = $request->get('arguments');
            $listing = $tenants->resolve(is_array($arguments) ? ($arguments[$argument] ?? null) : null);

            if (is_string($listing)) {
                return self::answer($request, $listing);
            }

            $context = ActionContext::mcp($actor, $listing->tenant, $this->locale);
            $entry = $catalog->mcpTool($context, $name);

            if ($entry === null || McpTool::advertises($entry, $context, $argument)) {
                return self::answer($request, $this->closed($candidate, $context, $listing, $tenants));
            }

            $this->tools = [new McpTool($entry, $context, $argument, $listing->name)];
        }

        return parent::runMethodHandle($request, $this->createContext());
    }

    /**
     * The registry's MCP entry of this name, or null: whether it is tenant-scoped is the same for every caller, so
     * looking it up before any tenant is resolved tells the caller nothing.
     */
    private static function candidate(string $name): ?Entry
    {
        foreach (app(ActionRegistry::class)->on(Surface::Mcp) as $entry) {
            if ($entry->name === $name) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Why a tenant-scoped tool cannot run in the tenant its call named: the action's own refusal, naming the tenant,
     * or that it is not available there. Never a crash's text.
     */
    private function closed(Entry $candidate, ActionContext $context, Listing $listing, TenantArgument $tenants): string
    {
        $stop = app(Runner::class)->exposure($candidate, $context, Door::Mcp);

        return $stop?->kind() === OutcomeKind::Refused
            ? $tenants->line('in_tenant', ['tenant' => $listing->name, 'sentence' => $stop->forModel()])
            : $tenants->line('tenant_closed', ['action' => $candidate->name, 'tenant' => $listing->name]);
    }

    /**
     * An error result carrying one sentence, the shape a refused call has.
     */
    private static function answer(JsonRpcRequest $request, string $sentence): JsonRpcResponse
    {
        return JsonRpcResponse::result($request->id, ['content' => [['type' => 'text', 'text' => $sentence]], 'isError' => true]);
    }

    /**
     * Refuse a member of the wrong JSON type as invalid params, the client's mistake rather than the server's error.
     *
     * @upstream A tool name, prompt name, resource uri, cursor or page size of the wrong type answers invalid params.
     *
     * @throws JsonRpcException
     */
    private static function refuseWrongTypes(JsonRpcRequest $request): void
    {
        $members = match ($request->method) {
            'tools/call', 'prompts/get' => ['name' => 'a string'],
            'resources/read' => ['uri' => 'a string'],
            'tools/list', 'resources/list', 'resources/templates/list', 'prompts/list' => ['cursor' => 'a string', 'per_page' => 'an integer'],
            default => [],
        };

        foreach ($members as $member => $type) {
            $value = $request->get($member);

            if ($value !== null && ! ($type === 'a string' ? is_string($value) : is_int($value))) {
                throw new JsonRpcException("Invalid params: The [{$member}] member must be {$type}.", ErrorCode::INVALID_PARAMS->value, $request->id);
            }
        }
    }

    /**
     * The caller's context, worked out once per server.
     */
    private function caller(): ?ActionContext
    {
        if ($this->caller === false) {
            $this->caller = $this->context(request(), $this->locale);
        }

        return $this->caller;
    }

    /**
     * The caller's context, or null when nothing may be listed: MCP off, no actor, an unknown or a foreign tenant.
     */
    private function context(Request $request, string $locale): ?ActionContext
    {
        $actor = $request->user();

        if (! config('agentic-actions.surfaces.mcp') || ! $actor instanceof Authenticatable) {
            return null;
        }

        $segment = $request->route()?->parameter((string) config('agentic-actions.tenant.parameter'));
        $tenant = $segment === null ? null : McpMount::tenant($segment);

        // A tenant the actor may not enter takes the unknown tenant's path: the same answer after the same work, and
        // no per-action membership checks. A null effect is the listing question of ChecksMembership.
        if ($segment !== null && ($tenant === null || ! Tenants::member($actor, $tenant, null))) {
            return null;
        }

        return ActionContext::mcp($actor, $tenant, $locale);
    }

    /**
     * The actor's stored preference when it has one the translator can read, else the app's locale.
     */
    private static function locale(Authenticatable $actor): string
    {
        $preferred = $actor instanceof HasLocalePreference ? $actor->preferredLocale() : null;

        return is_string($preferred) && $preferred !== '' && strpbrk($preferred, '/\\') === false ? $preferred : app()->getLocale();
    }
}
