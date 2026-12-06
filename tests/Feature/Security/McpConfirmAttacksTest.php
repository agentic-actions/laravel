<?php

use Tests\Fixtures\Elicitation\McpAskingTeamPost;
use Tests\Fixtures\Mcp\Confirm\ConfirmDeletePost;
use Tests\Fixtures\Mcp\Confirm\ConfirmEmailPost;
use Tests\Fixtures\Mcp\Confirm\Confirming;
use Tests\Fixtures\Mcp\McpEnvironment;
use Workbench\App\Models\Post;
use Workbench\App\Models\Team;
use Workbench\App\Models\User;

/*
 * The attacker is an MCP client's model holding a token that lists a confirmed Destructive or External action. It wants
 * the action to run without the person agreeing to that very call: by replaying a code, by spending one on other input,
 * another tenant or another action, by borrowing a code minted for another token, or by inventing one. Each attack
 * asserts that nothing ran and the answer gives nothing away.
 */

uses(McpEnvironment::class);

beforeEach(function () {
    ConfirmDeletePost::$handled = [];
    ConfirmEmailPost::$sent = [];

    $this->bootMcp(Confirming::config());

    $this->user = User::factory()->create();
    $this->acme = Team::factory()->create(['name' => 'Acme', 'slug' => 'acme']);
    $this->globex = Team::factory()->create(['name' => 'Globex', 'slug' => 'globex']);
    $this->acme->users()->attach($this->user);
    $this->globex->users()->attach($this->user);
    $this->token = Confirming::token($this->user);

    Post::query()->forceCreate(['user_id' => $this->user->id, 'team_id' => $this->acme->id, 'title' => 'Acme plan', 'body' => 'x', 'status' => 'draft']);
    Post::query()->forceCreate(['user_id' => $this->user->id, 'team_id' => $this->globex->id, 'title' => 'Acme plan', 'body' => 'x', 'status' => 'draft']);
});

const MCP_CONFIRM_INVALID = 'Not done: this confirmation does not fit this call, or it expired or was already used. Nothing ran. Call again without "confirm" to ask the person again.';

it('runs nothing for a code spent on another call, and the code is then spent for its own call too', function (string $path, string $name, array $arguments) {
    $code = Confirming::code(Confirming::call('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan'])[0]);

    expect(Confirming::call($path, $this->token, $name, [...$arguments, 'confirm' => $code]))->toBe([MCP_CONFIRM_INVALID, true])
        ->and(Confirming::call('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan', 'confirm' => $code]))->toBe([MCP_CONFIRM_INVALID, true])
        ->and([ConfirmDeletePost::$handled, ConfirmEmailPost::$sent])->toBe([[], []])
        ->and(Post::query()->count())->toBe(2);
})->with([
    'swapped input' => ['/mcp/t/acme', 'confirm-delete-post', ['title' => 'Other plan']],
    'another tenant, same input' => ['/mcp/t/globex', 'confirm-delete-post', ['title' => 'Acme plan']],
    'another action' => ['/mcp/t/acme', 'confirm-email-post', ['title' => 'Acme plan', 'to' => 'a@example.com']],
]);

it('runs a code once, and nothing for it replayed', function () {
    $code = Confirming::code(Confirming::call('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan'])[0]);

    expect(Confirming::call('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan', 'confirm' => $code])[1])->toBeFalse()
        ->and(Confirming::call('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan', 'confirm' => $code]))->toBe([MCP_CONFIRM_INVALID, true])
        ->and(ConfirmDeletePost::$handled)->toBe([[$this->acme->id, 'Acme plan']]);
});

it('runs nothing for a code minted for another token, of another person or of the same one, and leaves it to that token', function (bool $samePerson) {
    $other = $samePerson ? $this->user : User::factory()->create();
    $this->acme->users()->syncWithoutDetaching([$other->id]);
    $owner = Confirming::token($other);
    $code = Confirming::code(Confirming::call('/mcp/t/acme', $owner, 'confirm-delete-post', ['title' => 'Acme plan'])[0]);

    expect(Confirming::call('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan', 'confirm' => $code]))->toBe([MCP_CONFIRM_INVALID, true])
        ->and(ConfirmDeletePost::$handled)->toBe([])
        ->and(Confirming::call('/mcp/t/acme', $owner, 'confirm-delete-post', ['title' => 'Acme plan', 'confirm' => $code])[1])->toBeFalse()
        ->and(ConfirmDeletePost::$handled)->toBe([[$this->acme->id, 'Acme plan']]);
})->with([
    'another person' => [false],
    'the same person' => [true],
]);

it('runs nothing for a confirm the model sends on its first call, and mints no code for it', function (mixed $forged) {
    expect(Confirming::call('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan', 'confirm' => $forged]))->toBe([MCP_CONFIRM_INVALID, true])
        ->and(ConfirmDeletePost::$handled)->toBe([])
        ->and(Post::query()->count())->toBe(2);
})->with([
    'a code it invented' => ['0123456789abcdef'],
    'yes' => ['yes'],
    'true' => [true],
    'a list' => [['0123456789abcdef']],
]);

it('runs nothing for a confirmation form\'s accept sent with another token, and asks that token\'s person afresh', function () {
    $asked = Confirming::form('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan']);
    $other = Confirming::token($this->user);

    $borrowed = Confirming::form('/mcp/t/acme', $other, 'confirm-delete-post', ['title' => 'Acme plan'], Confirming::answer($asked, 'confirm-delete-post', 'accept'));

    expect($borrowed->json('result.resultType'))->toBe('input_required')
        ->and(ConfirmDeletePost::$handled)->toBe([]);
});

it('never takes a form\'s request state for a confirmation\'s, nor the reverse', function () {
    $this->bootMcp(Confirming::config(extra: ['agentic-actions.discovery.classes' => [ConfirmDeletePost::class, McpAskingTeamPost::class]]));
    $user = User::factory()->create();
    Team::factory()->create(['slug' => 'initech'])->users()->attach($user);
    $token = Confirming::token($user);
    McpAskingTeamPost::$handled = [];

    $confirming = Confirming::form('/mcp/t/initech', $token, 'confirm-delete-post', ['title' => 'Plan']);
    $asking = Confirming::form('/mcp/t/initech', $token, 'mcp-asking-team-post', ['title' => 'Launch']);
    $accept = fn (string $name, mixed $state): array => ['inputResponses' => [$name => ['action' => 'accept', 'content' => ['title' => 'Launch', 'body' => 'Hi', 'status' => 'draft']]], 'requestState' => $state];

    expect(Confirming::form('/mcp/t/initech', $token, 'confirm-delete-post', ['title' => 'Plan'], $accept('confirm-delete-post', $asking->json('result.requestState')))->json('error.code'))->toBe(-32602)
        ->and(Confirming::form('/mcp/t/initech', $token, 'mcp-asking-team-post', ['title' => 'Launch'], $accept('mcp-asking-team-post', $confirming->json('result.requestState')))->json('error.code'))->toBe(-32602)
        ->and(ConfirmDeletePost::$handled)->toBe([])
        ->and(McpAskingTeamPost::$handled)->toBe([]);
});
