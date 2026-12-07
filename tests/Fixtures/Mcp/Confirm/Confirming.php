<?php

namespace Tests\Fixtures\Mcp\Confirm;

use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\Mcp\Actions\McpDeletePost;
use Tests\Fixtures\Mcp\Actions\McpTeamRead;
use Tests\Fixtures\Mcp\JsonRpc;
use Tests\Fixtures\Mcp\Stores\StoreDirectory;
use Workbench\App\Models\User;

/**
 * The confirmed-action tests' environment and client: the confirmed fixtures on the tenant path (or the base path in
 * stores mode), a token holding every effect's ability, and calls as a client without forms or with them. Used inside
 * a test case that uses McpEnvironment.
 */
final class Confirming
{
    /**
     * The confirmed fixtures, a tenant Read, and a bare-exposed Destructive account action, on the tenant path; with
     * $stores, the base path "mcp" serves the tenant ones by a "store" argument too.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function config(bool $stores = false, array $extra = []): array
    {
        return [
            'agentic-actions.discovery.paths' => [],
            'agentic-actions.discovery.classes' => [ConfirmDeletePost::class, ConfirmEmailPost::class, McpTeamRead::class, McpDeletePost::class],
            ...($stores ? [
                'agentic-actions.mcp.path' => 'mcp',
                'agentic-actions.mcp.tenant_argument' => 'store',
                'agentic-actions.tenant.directory' => StoreDirectory::class,
                'agentic-actions.mcp.sanctum_all_tenants' => true,
            ] : []),
            ...$extra,
        ];
    }

    /**
     * A token on the person that holds every effect's ability.
     */
    public static function token(User $user): string
    {
        return $user->createToken('client', ['actions:read', 'actions:write', 'actions:destructive', 'actions:external'])->plainTextToken;
    }

    /**
     * Call a tool as a client without forms and return [text, isError].
     *
     * @param  array<string, mixed>  $arguments
     * @return array{0: string, 1: bool}
     */
    public static function call(string $path, string $token, string $name, array $arguments): array
    {
        $response = test()->mcp($path, JsonRpc::call($name, $arguments), $token)->assertOk();

        return [(string) $response->json('result.content.0.text'), (bool) $response->json('result.isError')];
    }

    /**
     * The code a first answer gave.
     */
    public static function code(string $text): string
    {
        expect(preg_match('/"confirm" set to "([0-9a-f]{16})"/', $text, $match))->toBe(1);

        return $match[1];
    }

    /**
     * Call a tool as a client that shows forms, with a retry's inputResponses and requestState.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $retry
     * @return TestResponse<Response>
     */
    public static function form(string $path, string $token, string $name, array $arguments, array $retry = []): TestResponse
    {
        [$body, $headers] = JsonRpc::current('tools/call', ['name' => $name, 'arguments' => (object) $arguments, ...$retry], capabilities: ['elicitation' => (object) ['form' => (object) []]]);

        return test()->mcp($path, $body, $token, $headers);
    }

    /**
     * A retry answering the form a first response asked for.
     *
     * @param  TestResponse<Response>  $asked
     * @return array<string, mixed>
     */
    public static function answer(TestResponse $asked, string $name, string $action): array
    {
        return ['inputResponses' => [$name => ['action' => $action, 'content' => []]], 'requestState' => $asked->json('result.requestState')];
    }
}
