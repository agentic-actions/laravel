<?php

use Tests\Fixtures\Mcp\Confirm\ConfirmDeletePost;
use Tests\Fixtures\Mcp\Confirm\Confirming;
use Tests\Fixtures\Mcp\Stores\StoreDirectory;
use Tests\Fixtures\Mcp\Stores\StorePosts;
use Tests\Fixtures\OAuth\Flow;
use Workbench\App\Models\Post;
use Workbench\App\Models\Team;
use Workbench\App\Models\User;

/*
 * An OAuth connection reaches a confirmed Destructive action when the person approved its scope, and each call still
 * waits for that call's confirmation; a connection approved without the scope never sees it.
 */

beforeEach(function () {
    StoreDirectory::reset();
    ConfirmDeletePost::$handled = [];

    $this->useOAuth(Flow::stores(['agentic-actions.discovery.classes' => [StorePosts::class, ConfirmDeletePost::class]]));

    $this->alice = User::factory()->create();
    $this->acme = Team::factory()->create(['name' => 'Acme', 'slug' => 'acme']);
    $this->acme->users()->attach($this->alice);

    Post::query()->forceCreate(['user_id' => $this->alice->id, 'team_id' => $this->acme->id, 'title' => 'Acme plan', 'body' => 'x', 'status' => 'draft']);

    $this->flow = new Flow($this);
});

/**
 * Call a tool on the base path with an OAuth token: [text, isError].
 *
 * @param  array<string, mixed>  $arguments
 * @return array{0: string, 1: bool}
 */
function scopedCall(Flow $flow, string $token, array $arguments): array
{
    $response = $flow->mcp($token, '/mcp', 'tools/call', ['name' => 'confirm-delete-post', 'arguments' => $arguments])->assertOk();

    return [(string) $response->json('result.content.0.text'), (bool) $response->json('result.isError')];
}

it('offers the destructive scope on the path that serves a confirmed action, and runs a call only once it is confirmed', function () {
    $this->flow->register()->authorize($this->alice, url('/mcp'), 'actions:read actions:destructive')->assertOk()->assertSee('Delete what you can delete');
    $token = $this->flow->connect($this->alice, url('/mcp'), 'actions:read actions:destructive');

    expect($this->flow->tools($token, '/mcp'))->toContain('confirm-delete-post');

    [$text, $error] = scopedCall($this->flow, $token, ['title' => 'Acme plan']);

    expect($error)->toBeTrue()
        ->and($text)->toStartWith('In "Acme": Not done yet: the person must confirm this call first.')
        ->and(ConfirmDeletePost::$handled)->toBe([]);

    expect(scopedCall($this->flow, $token, ['title' => 'Acme plan', 'confirm' => Confirming::code($text)]))->toBe(['In "Acme": Deleted Acme plan.', false])
        ->and(ConfirmDeletePost::$handled)->toBe([[$this->acme->id, 'Acme plan']]);
});

it('never lists or runs a confirmed action for a connection approved without its scope', function () {
    $token = $this->flow->connect($this->alice, url('/mcp'), 'actions:read');

    expect($this->flow->tools($token, '/mcp'))->not->toContain('confirm-delete-post');

    $this->flow->mcp($token, '/mcp', 'tools/call', ['name' => 'confirm-delete-post', 'arguments' => ['title' => 'Acme plan']])
        ->assertJsonPath('error.message', 'Tool [confirm-delete-post] not found.');

    expect(ConfirmDeletePost::$handled)->toBe([]);
});
