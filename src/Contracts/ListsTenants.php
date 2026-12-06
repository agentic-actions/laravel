<?php

namespace AgenticActions\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * The tenants a person may use over the base MCP path when mcp.tenant_argument is set, named by tenant.directory. The
 * package keeps only instances of tenant.model the person passes membership for, so a tenant listed by mistake is never
 * reachable through it.
 *
 * @api
 */
interface ListsTenants
{
    /**
     * The person's tenants, in the order a person reads them.
     *
     * @return iterable<Model>
     */
    public function tenants(Authenticatable $person): iterable;

    /**
     * How the tenant reads for this person: its name, its handle (an address that is unique across the app, such as a
     * domain), optional aliases (other addresses or short names), optional details shown beside it (such as the
     * person's role or the plan), and whether the person may use it over MCP now, with the reason when not.
     *
     * @return array{name: string, handle: string, aliases?: list<string>, details?: array<string, scalar|null>, available?: bool, reason?: string}
     */
    public function describe(Model $tenant, Authenticatable $person): array;
}
