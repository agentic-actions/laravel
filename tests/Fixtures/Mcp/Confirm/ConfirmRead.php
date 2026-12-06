<?php

namespace Tests\Fixtures\Mcp\Confirm;

use AgenticActions\Action;
use AgenticActions\ActionContext;
use AgenticActions\Attributes\Expose;
use AgenticActions\Effect;

/**
 * A Read that asks MCP to confirm each call, which means nothing for a Read: actions:check fails it.
 */
#[Expose(mcp: 'confirm')]
final class ConfirmRead extends Action
{
    protected string $description = 'Read the team\'s posts.';

    protected ?Effect $effect = Effect::Read;

    /**
     * Anyone signed in.
     */
    public function authorize(ActionContext $context): bool
    {
        return $context->actor !== null;
    }

    /**
     * Nothing to read.
     */
    public function handle(): bool
    {
        return true;
    }
}
