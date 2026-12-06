<?php

namespace Tests\Fixtures\Mcp\Stores;

use AgenticActions\Action;
use AgenticActions\ActionContext;
use AgenticActions\Attributes\Expose;
use AgenticActions\Effect;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * An account-level Read: the person's own name.
 */
#[Expose]
final class AccountName extends Action
{
    protected string $description = 'Read the signed-in person\'s name.';

    protected ?Effect $effect = Effect::Read;

    protected bool $tenantScoped = false;

    /**
     * The name.
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required(),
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
     * The name.
     *
     * @return array{name: string}
     */
    public function handle(ActionContext $context): array
    {
        return ['name' => (string) $context->actor()->getAttribute('name')];
    }
}
