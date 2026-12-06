<?php

namespace Tests\Fixtures\Mcp\Confirm;

use AgenticActions\Action;
use AgenticActions\ActionContext;
use AgenticActions\Attributes\Expose;
use AgenticActions\Effect;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\ValidatedInput;
use Workbench\App\Models\Post;

/**
 * A tenant-scoped Destructive action MCP serves only after the person confirms each call. It records each run.
 */
#[Expose(mcp: 'confirm')]
final class ConfirmDeletePost extends Action
{
    protected string $description = 'Delete one of the team\'s posts by its title.';

    protected ?Effect $effect = Effect::Destructive;

    /**
     * The runs, as [team id, title].
     *
     * @var list<array{0: int, 1: string}>
     */
    public static array $handled = [];

    /**
     * The post's title.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->max(60)->required(),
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
        return ['Post' => $input->string('title')->toString()];
    }

    /**
     * Delete the team's post of that title.
     */
    public function handle(ActionContext $context, ValidatedInput $input): string
    {
        $title = $input->string('title')->toString();
        self::$handled[] = [(int) $context->tenant()->getKey(), $title];

        Post::query()->where('team_id', $context->tenant()->getKey())->where('title', $title)->delete();

        return "Deleted {$title}.";
    }

    /**
     * What the model hears.
     */
    public function modelReply(mixed $result, ActionContext $context): ?string
    {
        return is_string($result) ? $result : null;
    }
}
