<?php

namespace Tests\Fixtures\Mcp\Confirm;

use AgenticActions\Action;
use AgenticActions\ActionContext;
use AgenticActions\Attributes\Expose;
use AgenticActions\Effect;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * A confirmed Destructive action whose own input has a "confirm" field, which the confirmation code would shadow on
 * MCP: actions:check fails it.
 */
#[Expose(mcp: 'confirm')]
final class ConfirmShadowed extends Action
{
    protected string $description = 'Archive every post.';

    protected ?Effect $effect = Effect::Destructive;

    /**
     * Whether the caller really means it.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'confirm' => $schema->boolean()->required(),
        ];
    }

    /**
     * Anyone signed in.
     */
    public function authorize(ActionContext $context): bool
    {
        return $context->actor !== null;
    }

    /**
     * Nothing to archive.
     */
    public function handle(): bool
    {
        return true;
    }
}
