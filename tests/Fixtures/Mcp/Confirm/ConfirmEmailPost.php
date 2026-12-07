<?php

namespace Tests\Fixtures\Mcp\Confirm;

use AgenticActions\Action;
use AgenticActions\ActionContext;
use AgenticActions\Attributes\Expose;
use AgenticActions\Effect;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\ValidatedInput;

/**
 * A tenant-scoped External action MCP serves only after the person confirms each call: it would email a post to an
 * address. It records each run instead of sending.
 */
#[Expose(mcp: 'confirm')]
final class ConfirmEmailPost extends Action
{
    protected string $description = 'Email one of the team\'s posts to an address.';

    protected ?Effect $effect = Effect::External;

    /**
     * The runs, as [team id, title, address].
     *
     * @var list<array{0: int, 1: string, 2: string}>
     */
    public static array $sent = [];

    /**
     * The post's title and the address.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->max(60)->required(),
            'to' => $schema->string()->format('email')->required(),
        ];
    }

    /**
     * Any member; membership already ran.
     */
    public function authorize(ActionContext $context, ValidatedInput $input): bool
    {
        return $context->actor !== null;
    }

    /**
     * What the person confirms.
     *
     * @return array<string, string>
     */
    public function approvalSummary(ActionContext $context, ValidatedInput $input): array
    {
        return ['Post' => $input->string('title')->toString(), 'To' => $input->string('to')->toString()];
    }

    /**
     * Record the email.
     */
    public function handle(ActionContext $context, ValidatedInput $input): string
    {
        self::$sent[] = [(int) $context->tenant()->getKey(), $input->string('title')->toString(), $input->string('to')->toString()];

        return 'Sent.';
    }

    /**
     * What the model hears.
     */
    public function modelReply(mixed $result, ActionContext $context): ?string
    {
        return is_string($result) ? $result : null;
    }
}
