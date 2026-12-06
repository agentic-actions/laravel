<?php

namespace Tests\Fixtures\Mcp\Extra;

use AgenticActions\Action;
use AgenticActions\ActionContext;
use AgenticActions\Attributes\Expose;
use AgenticActions\Effect;

/**
 * An MCP Write that reaches outside the app ($openWorld), with no title of its own. Discovered only by the tests that
 * name it.
 */
#[Expose]
final class McpEmailPost extends Action
{
    protected string $description = 'Email a post to its author.';

    protected ?Effect $effect = Effect::Write;

    protected bool $openWorld = true;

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
