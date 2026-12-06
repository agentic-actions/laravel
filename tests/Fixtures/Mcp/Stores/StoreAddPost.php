<?php

namespace Tests\Fixtures\Mcp\Stores;

use AgenticActions\Action;
use AgenticActions\ActionContext;
use AgenticActions\Attributes\Expose;
use AgenticActions\Effect;
use AgenticActions\Refusal;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\ValidatedInput;
use Workbench\App\Models\Post;

/**
 * A store's Write: add a draft post. A viewer is refused with the app's own sentence.
 */
#[Expose]
final class StoreAddPost extends Action
{
    protected string $description = 'Add a draft post to the store.';

    protected ?Effect $effect = Effect::Write;

    protected array $touches = ['posts'];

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
     * Anyone but a viewer of this store.
     *
     * @throws Refusal for a viewer
     */
    public function authorize(ActionContext $context): bool
    {
        if ((StoreDirectory::$roles[(int) $context->tenant()->getKey()] ?? 'owner') === 'viewer') {
            throw Refusal::make('Your role in this store does not allow this.');
        }

        return $context->actor !== null;
    }

    /**
     * Save the draft in the store.
     */
    public function handle(ActionContext $context, ValidatedInput $input): string
    {
        Post::query()->forceCreate([
            'title' => $input->string('title')->toString(),
            'body' => 'x',
            'status' => 'draft',
            'team_id' => $context->tenant()->getKey(),
            'user_id' => $context->actor()->getAuthIdentifier(),
        ]);

        return 'Added '.$input->string('title')->toString().'.';
    }

    /**
     * What the model hears.
     */
    public function modelReply(mixed $result, ActionContext $context): ?string
    {
        return is_string($result) ? $result : null;
    }
}
