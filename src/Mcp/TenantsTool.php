<?php

namespace AgenticActions\Mcp;

use AgenticActions\Tenancy\Listing;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * The base path's list of the tenants a connection may act in, such as list-stores: every directory tenant for a
 * connection to all of them, the bound one alone for a narrowed connection (none once it is unavailable). Listed and
 * answered only for a credential with the read ability.
 *
 * @internal
 */
final class TenantsTool extends Tool
{
    /**
     * Create the tool for one request's tenants.
     */
    public function __construct(private readonly TenantArgument $tenants)
    {
        $this->name = TenantArgument::listTool();
        $this->title = Str::ucfirst(str_replace('-', ' ', $this->name));
        $this->description = $tenants->line('list_description');
    }

    /**
     * It reads, again and again, and nothing outside the app.
     *
     * @return array<string, bool>
     */
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'idempotentHint' => true, 'openWorldHint' => false];
    }

    /**
     * A sentence, then after three dashes the tenants and the connection: "all", or {":argument": its tenant's name}.
     */
    public function handle(Request $request): Response
    {
        $tenants = $this->tenants;
        $sentence = match (true) {
            $tenants->narrowed && $tenants->bound?->available === true => $tenants->line('listed_one', ['tenant' => $tenants->bound->name]),
            $tenants->narrowed && $tenants->bound !== null => $tenants->unusable($tenants->bound),
            $tenants->narrowed => $tenants->line('tenant_unavailable'),
            $tenants->listings === [] => $tenants->line('listed_none'),
            $tenants->available() === [] => $tenants->line('listed_unavailable'),
            default => $tenants->counted('listed', count($tenants->available())),
        };

        $data = [
            Str::plural((string) TenantArgument::name()) => array_map(fn (Listing $listing): array => $listing->toArray(), $tenants->listings),
            'connection' => $tenants->narrowed ? [(string) TenantArgument::name() => $tenants->bound?->name] : 'all',
        ];

        return Response::text($sentence."\n---\n".json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
