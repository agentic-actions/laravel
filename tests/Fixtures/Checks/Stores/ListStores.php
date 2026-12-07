<?php

namespace Tests\Fixtures\Checks\Stores;

use AgenticActions\Action;
use AgenticActions\ActionContext;
use AgenticActions\Attributes\Expose;
use AgenticActions\Effect;

/**
 * An account-level MCP action named like the package's list tool for a "store" argument.
 */
#[Expose(mcp: true)]
final class ListStores extends Action
{
    protected string $description = 'List the account\'s stores.';

    protected ?Effect $effect = Effect::Read;

    protected bool $tenantScoped = false;

    /**
     * Any signed-in person.
     */
    public function authorize(ActionContext $context): bool
    {
        return $context->actor !== null;
    }

    /**
     * Never reached by these tests.
     */
    public function handle(ActionContext $context): mixed
    {
        return null;
    }
}
