<?php

use AgenticActions\OAuth\BindConsent;
use AgenticActions\OAuth\McpConnection;
use Tests\Fixtures\Mcp\Stores\StoreDirectory;
use Tests\Fixtures\OAuth\Flow;
use Workbench\App\Models\Post;
use Workbench\App\Models\Team;
use Workbench\App\Models\User;

/*
 * The consent screen of the base path while it takes a tenant argument: the person connects the client to every store
 * they may use, or to one, and that choice is the connection's tenant, which narrows its tokens.
 */

beforeEach(function () {
    StoreDirectory::reset();

    $this->useOAuth(Flow::stores());

    $this->alice = User::factory()->create(['email' => 'alice@example.com']);
    $this->acme = Team::factory()->create(['name' => 'Acme', 'slug' => 'acme']);
    $this->globex = Team::factory()->create(['name' => 'Globex', 'slug' => 'globex']);
    $this->acme->users()->attach($this->alice);
    $this->globex->users()->attach($this->alice);

    Post::query()->forceCreate(['user_id' => $this->alice->id, 'team_id' => $this->acme->id, 'title' => 'Acme plan', 'body' => 'x', 'status' => 'draft']);
    Post::query()->forceCreate(['user_id' => $this->alice->id, 'team_id' => $this->globex->id, 'title' => 'Globex plan', 'body' => 'x', 'status' => 'draft']);

    $this->flow = new Flow($this);
});

/**
 * Call a tool on the base path with an OAuth token: [text, isError].
 *
 * @param  array<string, mixed>  $arguments
 * @return array{0: string, 1: bool}
 */
function pickerCall(Flow $flow, string $token, string $name, array $arguments = []): array
{
    $response = $flow->mcp($token, '/mcp', 'tools/call', ['name' => $name, 'arguments' => (object) $arguments])->assertOk();

    return [(string) $response->json('result.content.0.text'), (bool) $response->json('result.isError')];
}

it('offers every store, chosen by default, then each store the person may use now, by name and address', function () {
    $initech = Team::factory()->create(['name' => 'Initech', 'slug' => 'initech']);
    $initech->users()->attach($this->alice);
    StoreDirectory::$unavailable[$initech->id] = 'Suspended.';

    $this->flow->register();
    $response = $this->flow->authorize($this->alice, 'http://localhost/mcp')->assertOk();

    expect($response->viewData('choices'))->toBe([
        'field' => 'tenant',
        'label' => 'Choose the stores it can use:',
        'options' => [
            ['value' => '', 'name' => 'All my stores', 'address' => null],
            ['value' => (string) $this->acme->id, 'name' => 'Acme', 'address' => 'acme.shop.test'],
            ['value' => (string) $this->globex->id, 'name' => 'Globex', 'address' => 'globex.shop.test'],
        ],
    ])->and($response->viewData('tenant'))->toBeNull();

    $response->assertSee('<input type="radio" form="agentic-actions-approve" name="tenant" value="" checked>', false)
        ->assertSee('id="agentic-actions-approve"', false)
        ->assertDontSee('Initech');
});

it('connects every store when the person keeps the default: the union is listed and each store can be named', function (array $fields) {
    $token = $this->flow->connect($this->alice, 'http://localhost/mcp', fields: $fields);

    expect(McpConnection::for($this->alice)->sole()->tenant_id)->toBeNull()
        ->and(json_decode(explode("\n---\n", pickerCall($this->flow, $token, 'list-stores')[0])[1], true))->toMatchArray([
            'stores' => [
                ['name' => 'Acme', 'address' => 'acme.shop.test', 'role' => 'owner', 'available' => true],
                ['name' => 'Globex', 'address' => 'globex.shop.test', 'role' => 'owner', 'available' => true],
            ],
            'connection' => 'all',
        ])
        ->and(pickerCall($this->flow, $token, 'store-posts', ['store' => 'acme']))->toBe(["In \"Acme\": Found.\n---\n".json_encode(['titles' => ['Acme plan']]), false])
        ->and(pickerCall($this->flow, $token, 'store-posts', ['store' => 'globex']))->toBe(["In \"Globex\": Found.\n---\n".json_encode(['titles' => ['Globex plan']]), false]);
})->with([
    'no field' => [[]],
    'the empty choice' => [['tenant' => '']],
]);

it('connects one store: the connection names it, list-stores shows it alone, and a call naming another is refused', function () {
    $token = $this->flow->connect($this->alice, 'http://localhost/mcp', fields: ['tenant' => (string) $this->globex->id]);

    expect(McpConnection::for($this->alice)->sole())
        ->tenant_type->toBe($this->globex->getMorphClass())
        ->tenant_id->toBe($this->globex->id)
        ->and(pickerCall($this->flow, $token, 'list-stores'))->toBe(["This connection works only in \"Globex\".\n---\n".json_encode([
            'stores' => [['name' => 'Globex', 'address' => 'globex.shop.test', 'role' => 'owner', 'available' => true]],
            'connection' => ['store' => 'Globex'],
        ], JSON_UNESCAPED_SLASHES), false])
        ->and(pickerCall($this->flow, $token, 'store-add-post', ['title' => 'Hello', 'store' => 'acme']))
        ->toBe(['Not done: this connection only works in "Globex". Reconnect to use another store.', true])
        ->and(pickerCall($this->flow, $token, 'store-posts'))->toBe(["In \"Globex\": Found.\n---\n".json_encode(['titles' => ['Globex plan']]), false])
        ->and(Post::query()->where('title', 'Hello')->exists())->toBeFalse();
});

it('keeps the chosen store across a refresh', function () {
    $this->flow->connect($this->alice, 'http://localhost/mcp', fields: ['tenant' => (string) $this->acme->id]);
    $this->flow->refresh()->assertOk();

    expect(pickerCall($this->flow, $this->flow->accessToken(), 'store-posts', ['store' => 'globex']))
        ->toBe(['Not done: this connection only works in "Acme". Reconnect to use another store.', true])
        ->and(pickerCall($this->flow, $this->flow->accessToken(), 'store-posts'))->toBe(["In \"Acme\": Found.\n---\n".json_encode(['titles' => ['Acme plan']]), false]);
});

it('moves the connection to the new choice when the person approves the client again, and the earlier token stops', function () {
    $acme = $this->flow->connect($this->alice, 'http://localhost/mcp', fields: ['tenant' => (string) $this->acme->id]);
    $globex = $this->flow->connect($this->alice, 'http://localhost/mcp', fields: ['tenant' => (string) $this->globex->id]);

    expect(McpConnection::for($this->alice)->sole()->tenant_id)->toBe($this->globex->id)
        ->and(pickerCall($this->flow, $globex, 'store-posts'))->toBe(["In \"Globex\": Found.\n---\n".json_encode(['titles' => ['Globex plan']]), false]);

    $this->flow->mcp($acme, '/mcp')->assertUnauthorized();

    $all = $this->flow->connect($this->alice, 'http://localhost/mcp');

    expect(McpConnection::for($this->alice)->sole()->tenant_id)->toBeNull()
        ->and(pickerCall($this->flow, $all, 'store-posts', ['store' => 'acme'])[1])->toBeFalse();
});

it('refuses the screen to a person with no store they may use, and records nothing when an Allow is posted', function (Closure $stores) {
    $stores($this->alice, $this->acme, $this->globex);
    $this->flow->register();

    $this->flow->authorize($this->alice, 'http://localhost/mcp')
        ->assertForbidden()
        ->assertSee('You have no store you can connect yet. Once you can use one, connect again.');

    expect(session()->has(BindConsent::SESSION))->toBeFalse();

    $this->flow->approve();

    expect($this->flow->code)->toBeNull()
        ->and(McpConnection::query()->count())->toBe(0);
})->with([
    'none' => [fn (User $alice, Team $acme, Team $globex) => $alice->teams()->detach()],
    'none available' => [function (User $alice, Team $acme, Team $globex) {
        StoreDirectory::$unavailable = [$acme->id => 'Suspended.', $globex->id => 'Suspended.'];
    }],
]);

it('offers no choice on the base path without a tenant argument, and ignores a posted tenant', function () {
    $this->useOAuth(Flow::teams());
    $alice = User::factory()->create();
    $acme = Team::factory()->create(['name' => 'Acme', 'slug' => 'acme']);
    $acme->users()->attach($alice);
    $flow = new Flow($this);
    $flow->register();

    $response = $flow->authorize($alice, 'http://localhost/mcp/actions', 'actions:read')->assertOk();

    expect($response->viewData('choices'))->toBeNull();
    $response->assertDontSee('type="radio"', false)->assertDontSee('id="agentic-actions-approve"', false);

    $flow->approve(['tenant' => (string) $acme->id])->assertRedirect();

    expect(McpConnection::for($alice)->sole()->tenant_id)->toBeNull();
});

it('narrows a tenant path\'s connection to its tenant on the base path, and refuses it there without a tenant argument', function () {
    $token = $this->flow->connect($this->alice, url('/mcp/t/acme'), 'actions:read');

    expect($this->flow->tools($token, '/mcp'))->toBe(['list-stores', 'store-posts'])
        ->and(pickerCall($this->flow, $token, 'store-posts', ['store' => 'globex']))->toBe(['Not done: this connection only works in "Acme". Reconnect to use another store.', true]);

    config(['agentic-actions.mcp.tenant_argument' => null]);

    expect($this->flow->refused($token, '/mcp'))->toBeTrue();
});

it('lets a base-path connection picked for one store work on that store\'s path, and on no other store\'s', function () {
    $token = $this->flow->connect($this->alice, 'http://localhost/mcp', 'actions:read', ['tenant' => (string) $this->globex->id]);

    $globex = $this->flow->mcp($token, '/mcp/t/globex', 'tools/call', ['name' => 'store-posts', 'arguments' => (object) []])->assertOk();

    expect($this->flow->tools($token, '/mcp/t/globex'))->toBe(['store-posts'])
        ->and($globex->json('result.content.0.text'))->toBe("Found.\n---\n".json_encode(['titles' => ['Globex plan']]))
        ->and($this->flow->refused($token, '/mcp/t/acme'))->toBeTrue();
});

it('refuses a connection for every store on a store\'s path with invalid_token, so the client signs in again', function () {
    $token = $this->flow->connect($this->alice, 'http://localhost/mcp', 'actions:read');

    expect($this->flow->tools($token, '/mcp'))->toBe(['list-stores', 'account-name', 'store-posts'])
        ->and($this->flow->refused($token, '/mcp/t/acme'))->toBeTrue()
        ->and($this->flow->refused($token, '/mcp/t/'.$this->globex->id))->toBeTrue();
});

it('refuses a store\'s path to a person the directory lists it unavailable to, with the directory\'s reason, and records nothing', function () {
    StoreDirectory::$unavailable[$this->globex->id] = 'Your role in this store does not allow AI connections.';
    $this->flow->register();

    $this->flow->authorize($this->alice, 'http://localhost/mcp/t/globex')
        ->assertForbidden()
        ->assertSee('You cannot connect &quot;Globex&quot; now. Your role in this store does not allow AI connections.', false);

    expect(session(BindConsent::SESSION))->toBeNull()
        ->and(McpConnection::query()->count())->toBe(0);

    $this->flow->authorize($this->alice, 'http://localhost/mcp/t/acme')->assertOk();
});
