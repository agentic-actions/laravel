<?php

namespace Tests\Fixtures\Mcp\Extra;

use AgenticActions\Action;
use AgenticActions\ActionContext;
use AgenticActions\Attributes\Expose;
use AgenticActions\Effect;

/**
 * An MCP Write that only adds, with a title of its own. Discovered only by the tests that name it.
 */
#[Expose]
final class McpAddPost extends Action
{
    protected string $description = 'Add a draft post for the signed-in person.';

    protected ?Effect $effect = Effect::Write;

    protected bool $additive = true;

    protected ?string $title = 'Add a draft post';

    protected bool $tenantScoped = false;

    /**
     * Any signed-in person.
     */
    public function authorize(ActionContext $context): bool
    {
        return $context->actor !== null;
    }

    /**
     * Nothing to do.
     */
    public function handle(ActionContext $context): bool
    {
        return true;
    }
}
