<?php

namespace Tests\Fixtures\Hints;

use AgenticActions\Action;
use AgenticActions\ActionContext;
use AgenticActions\Effect;

/**
 * A Read that declares $additive, which only a Write may: actions:check fails it, and the MCP hints ignore it.
 */
final class AdditiveRead extends Action
{
    protected string $description = 'Count the posts of the signed-in person.';

    protected ?Effect $effect = Effect::Read;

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
    public function handle(ActionContext $context): int
    {
        return 0;
    }
}
