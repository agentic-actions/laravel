<?php

namespace Tests\Fixtures\Hints;

use AgenticActions\Action;
use AgenticActions\ActionContext;
use AgenticActions\Effect;

/**
 * A Destructive action that declares $additive, which only a Write may: actions:check fails it, and the MCP hints
 * still say destructive.
 */
final class AdditiveDelete extends Action
{
    protected string $description = 'Delete every draft post of the signed-in person.';

    protected ?Effect $effect = Effect::Destructive;

    protected bool $additive = true;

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
