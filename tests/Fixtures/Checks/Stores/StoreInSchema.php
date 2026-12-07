<?php

namespace Tests\Fixtures\Checks\Stores;

use AgenticActions\Action;
use AgenticActions\ActionContext;
use AgenticActions\Attributes\Expose;
use AgenticActions\Effect;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * A tenant-scoped MCP action whose own input already has a "store" field.
 */
#[Expose(mcp: true)]
final class StoreInSchema extends Action
{
    protected string $description = 'Read a store by its own field.';

    protected ?Effect $effect = Effect::Read;

    /**
     * A field of its own named like the tenant argument.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'store' => $schema->string(),
        ];
    }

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
