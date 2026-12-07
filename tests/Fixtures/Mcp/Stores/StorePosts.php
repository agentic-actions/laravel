<?php

namespace Tests\Fixtures\Mcp\Stores;

use AgenticActions\Action;
use AgenticActions\ActionContext;
use AgenticActions\Attributes\Expose;
use AgenticActions\Effect;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Workbench\App\Models\Post;

/**
 * A store's Read: its post titles.
 */
#[Expose]
final class StorePosts extends Action
{
    protected string $description = 'List the store\'s posts.';

    protected ?Effect $effect = Effect::Read;

    /**
     * The store's post titles.
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'titles' => $schema->array()->items($schema->string())->required(),
        ];
    }

    /**
     * Any member; membership already ran.
     */
    public function authorize(ActionContext $context): bool
    {
        return $context->actor !== null;
    }

    /**
     * The store's post titles.
     *
     * @return array{titles: list<string>}
     */
    public function handle(ActionContext $context): array
    {
        return ['titles' => Post::query()->where('team_id', $context->tenant()->getKey())->orderBy('id')->pluck('title')->all()];
    }
}
