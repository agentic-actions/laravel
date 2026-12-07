<?php

use AgenticActions\Mcp\McpMount;
use Tests\Fixtures\Mcp\Actions\McpTeamRead;
use Tests\Fixtures\Mcp\Confirm\ConfirmDeletePost;
use Tests\Fixtures\Mcp\Confirm\ConfirmEmailPost;
use Tests\Fixtures\Mcp\Confirm\Confirming;
use Tests\Fixtures\Mcp\JsonRpc;
use Tests\Fixtures\Mcp\McpEnvironment;
use Tests\Fixtures\Mcp\Stores\StoreDirectory;
use Workbench\App\Models\Post;
use Workbench\App\Models\Team;
use Workbench\App\Models\User;

/*
 * Destructive and External actions on MCP, opted in with #[Expose(mcp: 'confirm')]: listed for a token that holds their
 * ability, and every call runs only once the person confirmed that very call, in a form for a client that shows forms,
 * with a one-time code for any other. The code and the form's claim are ApprovalClaims' single-use claims, bound to the
 * person, the connection, the tenant, the action and the input (the attacks on that binding are in
 * Security/McpConfirmAttacksTest).
 */

uses(McpEnvironment::class);

beforeEach(function () {
    ConfirmDeletePost::$handled = [];
    ConfirmEmailPost::$sent = [];
    StoreDirectory::reset();

    $this->bootMcp(Confirming::config());

    $this->user = User::factory()->create();
    $this->acme = Team::factory()->create(['name' => 'Acme', 'slug' => 'acme']);
    $this->acme->users()->attach($this->user);
    $this->token = Confirming::token($this->user);

    Post::query()->forceCreate(['user_id' => $this->user->id, 'team_id' => $this->acme->id, 'title' => 'Acme plan', 'body' => 'x', 'status' => 'draft']);
});

it('lists a confirmed action, with its hints and an optional confirm argument, only for a token holding its ability, which is also the path\'s OAuth scope', function () {
    $tools = collect($this->mcp('/mcp/t/acme', JsonRpc::legacy('tools/list'), $this->token)->json('result.tools'))->keyBy('name');
    $readWrite = $this->user->createToken('client', ['actions:read', 'actions:write'])->plainTextToken;

    expect($tools->keys()->all())->toBe(['confirm-delete-post', 'confirm-email-post', 'mcp-team-read'])
        ->and($tools['confirm-delete-post']['annotations'])->toMatchArray(['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => false])
        ->and($tools['confirm-email-post']['annotations'])->toMatchArray(['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => true])
        ->and($tools['confirm-delete-post']['inputSchema']['properties']['confirm'])->toEqual(['type' => 'string', 'description' => 'Leave this out. Set it only to the code an earlier answer of this tool gave, once the person has agreed.'])
        ->and($tools['confirm-delete-post']['inputSchema']['required'])->toBe(['title'])
        ->and($tools['mcp-team-read']['inputSchema']['properties'] ?? [])->not->toHaveKey('confirm')
        ->and($this->mcp('/mcp/t/acme', JsonRpc::legacy('tools/list'), $readWrite)->json('result.tools.*.name'))->toBe(['mcp-team-read'])
        ->and(McpMount::scopes(true))->toBe(['actions:read', 'actions:destructive', 'actions:external']);

    // The one account-level action is a Destructive one under a bare #[Expose]: it opens no MCP path.
    $this->mcp('/mcp/actions', JsonRpc::legacy('tools/list'), $this->token)->assertNotFound();
});

it('runs a confirmed call with the code its first answer gave', function () {
    [$text, $error] = Confirming::call('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan']);
    $code = Confirming::code($text);

    expect([$text, $error])->toBe(['Not done yet: the person must confirm this call first. Tell them what it does (below) and ask whether to go ahead. If they agree, call confirm-delete-post again with the same arguments and "confirm" set to "'.$code.'". The code works once, only for this call, for 10 minutes.'
        ."\n---\n".json_encode(['confirm' => ['title' => 'This removes something and cannot be undone. Go ahead?', 'summary' => [['label' => 'Post', 'value' => 'Acme plan']]]]), true])
        ->and(ConfirmDeletePost::$handled)->toBe([]);

    expect(Confirming::call('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan', 'confirm' => $code]))->toBe(['Deleted Acme plan.', false])
        ->and(ConfirmDeletePost::$handled)->toBe([[$this->acme->id, 'Acme plan']])
        ->and(Post::query()->exists())->toBeFalse();
});

it('runs nothing once the code outlived mcp.confirm_ttl', function () {
    $this->bootMcp(Confirming::config(extra: ['agentic-actions.mcp.confirm_ttl' => 120]));
    $user = User::factory()->create();
    Team::factory()->create(['slug' => 'initech'])->users()->attach($user);
    $token = Confirming::token($user);

    [$text] = Confirming::call('/mcp/t/initech', $token, 'confirm-delete-post', ['title' => 'Plan']);
    $this->travel(121)->seconds();

    expect($text)->toContain('for 2 minutes.')
        ->and(Confirming::call('/mcp/t/initech', $token, 'confirm-delete-post', ['title' => 'Plan', 'confirm' => Confirming::code($text)])[1])->toBeTrue()
        ->and(ConfirmDeletePost::$handled)->toBe([]);
});

it('gives the real answer, and no code, to a call that would be refused as it is', function () {
    expect(Confirming::call('/mcp/t/acme', $this->token, 'confirm-email-post', ['title' => 'Acme plan', 'to' => 'not an address']))
        ->toBe(['Not done. Rejected: to (email).', true]);
});

it('confirms in a form for a client that shows forms, runs once on accept, and asks again for a replayed accept', function () {
    $asked = Confirming::form('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan']);

    expect($asked->json('result.resultType'))->toBe('input_required')
        ->and($asked->json('result.inputRequests.confirm-delete-post'))->toBe(['method' => 'elicitation/create', 'params' => [
            'mode' => 'form',
            'message' => "This removes something and cannot be undone. Go ahead?\nPost: Acme plan",
            'requestedSchema' => ['type' => 'object', 'properties' => []],
        ]])
        ->and(ConfirmDeletePost::$handled)->toBe([]);

    $accept = Confirming::answer($asked, 'confirm-delete-post', 'accept');
    $ran = Confirming::form('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan'], $accept);
    $replayed = Confirming::form('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan'], $accept);

    expect([$ran->json('result.content.0.text'), $ran->json('result.isError')])->toBe(['Deleted Acme plan.', false])
        ->and($replayed->json('result.resultType'))->toBe('input_required')
        ->and($replayed->json('result.requestState'))->not->toBe($accept['requestState'])
        ->and(ConfirmDeletePost::$handled)->toBe([[$this->acme->id, 'Acme plan']]);
});

it('runs nothing on a declined or cancelled confirmation, and spends its claim', function (string $action, string $sentence) {
    $asked = Confirming::form('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan']);

    $answered = Confirming::form('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan'], Confirming::answer($asked, 'confirm-delete-post', $action));
    $acceptedAfter = Confirming::form('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan'], Confirming::answer($asked, 'confirm-delete-post', 'accept'));

    expect([$answered->json('result.content.0.text'), $answered->json('result.isError')])->toBe([$sentence, true])
        ->and($acceptedAfter->json('result.resultType'))->toBe('input_required')
        ->and(ConfirmDeletePost::$handled)->toBe([]);
})->with([
    'decline' => ['decline', 'The person declined this call, so it did not run. Do not try it again unless they ask.'],
    'cancel' => ['cancel', 'Not done: the person closed the confirmation without answering, so nothing ran. Ask again only if it still matters.'],
]);

it('names the store in every sentence of both flows on the base path', function () {
    $this->bootMcp(Confirming::config(stores: true));
    $user = User::factory()->create();
    $acme = Team::factory()->create(['name' => 'Acme', 'slug' => 'acme']);
    $globex = Team::factory()->create(['name' => 'Globex', 'slug' => 'globex']);
    $acme->users()->attach($user);
    $globex->users()->attach($user);
    Post::query()->forceCreate(['user_id' => $user->id, 'team_id' => $acme->id, 'title' => 'Plan', 'body' => 'x', 'status' => 'draft']);
    $token = Confirming::token($user);

    [$first] = Confirming::call('/mcp', $token, 'confirm-delete-post', ['title' => 'Plan', 'store' => 'acme']);

    expect($first)->toStartWith('In "Acme": Not done yet: the person must confirm this call first.')
        ->and(Confirming::call('/mcp', $token, 'confirm-delete-post', ['title' => 'Plan', 'store' => 'globex', 'confirm' => Confirming::code($first)])[0])
        ->toBe('In "Globex": Not done: this confirmation does not fit this call, or it expired or was already used. Nothing ran. Call again without "confirm" to ask the person again.');

    $code = Confirming::code(Confirming::call('/mcp', $token, 'confirm-delete-post', ['title' => 'Plan', 'store' => 'acme'])[0]);

    expect(Confirming::call('/mcp', $token, 'confirm-delete-post', ['title' => 'Plan', 'store' => 'acme', 'confirm' => $code]))->toBe(['In "Acme": Deleted Plan.', false]);

    $email = ['title' => 'Plan', 'to' => 'a@example.com', 'store' => 'globex'];
    $asked = Confirming::form('/mcp', $token, 'confirm-email-post', $email);
    $declined = Confirming::form('/mcp', $token, 'confirm-email-post', $email, Confirming::answer($asked, 'confirm-email-post', 'decline'));

    expect($asked->json('result.inputRequests.confirm-email-post.params.message'))->toBe("\"Globex\": This reaches people or systems outside the app. Go ahead?\nPost: Plan\nTo: a@example.com")
        ->and($declined->json('result.content.0.text'))->toBe('In "Globex": The person declined this call, so it did not run. Do not try it again unless they ask.')
        ->and(ConfirmDeletePost::$handled)->toBe([[$acme->id, 'Plan']])
        ->and(ConfirmEmailPost::$sent)->toBe([]);
});

it('keeps an action mcp.never names, by name or class, off the list and the call', function () {
    $this->bootMcp(Confirming::config(extra: ['agentic-actions.mcp.never' => ['confirm-delete-post', McpTeamRead::class]]));
    $user = User::factory()->create();
    Team::factory()->create(['slug' => 'initech'])->users()->attach($user);
    $token = Confirming::token($user);

    expect($this->mcp('/mcp/t/initech', JsonRpc::legacy('tools/list'), $token)->json('result.tools.*.name'))->toBe(['confirm-email-post'])
        ->and($this->mcp('/mcp/t/initech', JsonRpc::call('confirm-delete-post', ['title' => 'Plan']), $token)->json('error.message'))->toBe('Tool [confirm-delete-post] not found.')
        ->and(ConfirmDeletePost::$handled)->toBe([]);
});

it('tells the client\'s model that an answer asking for a confirmation is no refusal, on both paths', function (bool $stores, string $sentence) {
    $this->bootMcp(Confirming::config(stores: $stores));
    $user = User::factory()->create();

    expect($this->mcp($stores ? '/mcp' : '/mcp/t/acme', JsonRpc::legacy('initialize', ['protocolVersion' => '2025-11-25']), Confirming::token($user))->json('result.instructions'))
        ->toContain($sentence);
})->with([
    'the tenant path' => [false, 'The one exception is an answer asking for the person\'s confirmation, which is not a refusal: ask the person, then call again as it says.'],
    'stores mode' => [true, 'There are two exceptions, and neither is a refusal: an answer asking which store, and one asking for the person\'s confirmation.'],
]);

it('mints and takes no code with mcp.confirm_code off: a client without forms is told nothing ran, and a form still confirms', function () {
    config(['agentic-actions.mcp.confirm_code' => false]);
    $refusal = 'Not done: this call needs the person\'s confirmation, which this client cannot ask for. Nothing ran. Tell the person what it does (below); they can do it in the app.'
        ."\n---\n".json_encode(['confirm' => ['title' => 'This removes something and cannot be undone. Go ahead?', 'summary' => [['label' => 'Post', 'value' => 'Acme plan']]]]);
    $tools = collect($this->mcp('/mcp/t/acme', JsonRpc::legacy('tools/list'), $this->token)->json('result.tools'))->keyBy('name');

    expect($tools['confirm-delete-post']['inputSchema']['properties'])->not->toHaveKey('confirm')
        ->and(Confirming::call('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan']))->toBe([$refusal, true])
        ->and(Confirming::call('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan', 'confirm' => '0123456789abcdef']))->toBe([$refusal, true])
        ->and(ConfirmDeletePost::$handled)->toBe([]);

    $asked = Confirming::form('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan']);
    $ran = Confirming::form('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan'], Confirming::answer($asked, 'confirm-delete-post', 'accept'));

    expect([$ran->json('result.content.0.text'), $ran->json('result.isError')])->toBe(['Deleted Acme plan.', false])
        ->and(ConfirmDeletePost::$handled)->toBe([[$this->acme->id, 'Acme plan']]);
});

it('takes no code minted while mcp.confirm_code was on once it is off', function () {
    $code = Confirming::code(Confirming::call('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan'])[0]);

    config(['agentic-actions.mcp.confirm_code' => false]);

    expect(Confirming::call('/mcp/t/acme', $this->token, 'confirm-delete-post', ['title' => 'Acme plan', 'confirm' => $code])[1])->toBeTrue()
        ->and(ConfirmDeletePost::$handled)->toBe([])
        ->and(Post::query()->count())->toBe(1);
});
