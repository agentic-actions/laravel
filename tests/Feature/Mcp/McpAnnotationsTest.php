<?php

use AgenticActions\Action;
use AgenticActions\ActionContext;
use AgenticActions\Exposure\ClassExposure;
use AgenticActions\Mcp\McpTool;
use Illuminate\Support\Arr;
use Tests\Fixtures\Hints\AdditiveDelete;
use Tests\Fixtures\Hints\AdditiveInvite;
use Tests\Fixtures\Hints\AdditiveRead;
use Tests\Fixtures\Mcp\Extra\McpAddPost;
use Tests\Fixtures\Mcp\Extra\McpEmailPost;
use Tests\Fixtures\Mcp\JsonRpc;
use Tests\Fixtures\Mcp\McpEnvironment;
use Workbench\App\Models\User;

/*
 * A tool's title and hints come from the action: $title, or the name as a headline; $additive takes destructiveHint off
 * a Write only; $openWorld, or an External effect, sends openWorldHint.
 */

uses(McpEnvironment::class);

it('sends $title, $additive and $openWorld on a listed Write, and the headline when no title is set', function () {
    $this->bootMcp(['agentic-actions.discovery.classes' => [McpAddPost::class, McpEmailPost::class]]);

    $token = User::factory()->create()->createToken('client', ['actions:read', 'actions:write'])->plainTextToken;
    $tools = collect($this->mcp('/mcp/actions', JsonRpc::legacy('tools/list'), $token)->assertOk()->json('result.tools'))->keyBy('name');

    // The annotations may also repeat the tool's title, which MCP allows there.
    expect($tools['mcp-add-post']['title'])->toBe('Add a draft post')
        ->and(Arr::except($tools['mcp-add-post']['annotations'], 'title'))->toBe(['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false])
        ->and($tools['mcp-email-post']['title'])->toBe('Mcp Email Post')
        ->and(Arr::except($tools['mcp-email-post']['annotations'], 'title'))->toBe(['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => true]);
});

it('ignores $additive on any effect but Write, and sends openWorldHint for every External action', function (string $class, array $hints) {
    /** @var class-string<Action> $class */
    $tool = new McpTool(ClassExposure::of($class), ActionContext::http(User::factory()->create()));

    expect($tool->annotations())->toBe($hints);
})->with([
    'a Read' => [AdditiveRead::class, ['readOnlyHint' => true, 'idempotentHint' => false, 'openWorldHint' => false]],
    'a Destructive action' => [AdditiveDelete::class, ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false]],
    'an External action without $openWorld' => [AdditiveInvite::class, ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => true]],
]);
