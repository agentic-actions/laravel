<?php

namespace Tests\Fixtures\Hints;

use AgenticActions\Action;
use AgenticActions\ActionContext;
use AgenticActions\Effect;

/**
 * An External action that declares $additive, which only a Write may, and not $openWorld: actions:check fails the
 * first, and the MCP hints say destructive and open-world whatever it declares.
 */
final class AdditiveInvite extends Action
{
    protected string $description = 'Invite a person to the team by email.';

    protected ?Effect $effect = Effect::External;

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
