<?php

namespace AgenticActions\OAuth;

use AgenticActions\Mcp\McpMount;
use AgenticActions\Mcp\TenantArgument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Routing\Route;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use WeakMap;

/**
 * One OAuth client a person connected to one of the package's MCP URLs: the base path, or one tenant's path, with the
 * scopes they approved there. A Passport token of that client and person counts only there, within those scopes; a
 * connection for one tenant counts on that tenant's path and, while the base path takes a tenant argument, on the base
 * path, in that tenant alone.
 *
 * @api
 *
 * @property string $client_id
 * @property list<string> $scopes
 * @property string $user_type
 * @property int|string $user_id
 * @property string|null $tenant_type
 * @property int|string|null $tenant_id
 */
final class McpConnection extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'agentic_mcp_connections';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = ['client_id', 'scopes'];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = ['scopes' => 'array'];

    /**
     * Each Passport token's connection, or false for none, looked up once per token object: every request's token is a
     * new object, so nothing outlives the request.
     *
     * @var WeakMap<AccessToken<mixed>, self|false>|null
     */
    private static ?WeakMap $tokens = null;

    /**
     * Passport's connection, so the approval and revoke() change both packages' rows in one transaction.
     */
    public function getConnectionName(): ?string
    {
        $connection = parent::getConnectionName() ?? config('passport.connection');

        return is_string($connection) ? $connection : null;
    }

    /**
     * The person's connections, newest first.
     *
     * @return Builder<self>
     */
    public static function for(Model $person): Builder
    {
        return self::query()->whereMorphedTo('user', $person)->latest();
    }

    /**
     * The connection of a Passport token's client and person, or null: a token without a client has none.
     *
     * @internal
     *
     * @param  AccessToken<mixed>  $token
     */
    public static function of(AccessToken $token, Model $person): ?self
    {
        $client = $token->toArray()['oauth_client_id'] ?? null;

        self::$tokens ??= new WeakMap;

        return (self::$tokens[$token] ??= (is_string($client) && $client !== '' ? self::for($person)->where('client_id', $client)->first() : null) ?? false) ?: null;
    }

    /**
     * Whether the connection counts on this package MCP route: one for every tenant on the base path; one for a tenant
     * on that tenant's path, and on the base path while it takes a tenant argument.
     *
     * @internal
     */
    public function countsOn(Route $route): bool
    {
        if ($this->tenant_type === null) {
            return $route->getName() === McpMount::ROUTE;
        }

        $model = config('agentic-actions.tenant.model');

        if (! is_string($model) || ! is_subclass_of($model, Model::class) || $this->tenant_type !== (new $model)->getMorphClass()) {
            return false;
        }

        return match ($route->getName()) {
            McpMount::ROUTE => TenantArgument::name() !== null,
            McpMount::TENANT_ROUTE => (string) McpMount::tenant($route->parameter((string) config('agentic-actions.tenant.parameter')))?->getKey() === (string) $this->tenant_id,
            default => false,
        };
    }

    /**
     * Passport's client.
     *
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Passport::clientModel(), 'client_id');
    }

    /**
     * The tenant the approved URL names; none for the base path.
     *
     * @return MorphTo<Model, $this>
     */
    public function tenant(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The person who approved.
     *
     * @return MorphTo<Model, $this>
     */
    public function user(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Revoke this client's tokens for this person, then delete the connection, in one transaction. The client stays:
     * its app may connect again, through the consent screen.
     */
    public function revoke(): void
    {
        $this->getConnection()->transaction(function (): void {
            $this->revokeTokens();
            $this->delete();
        });
    }

    /**
     * Revoke this client's access tokens, their refresh tokens and its unused codes for this person; the row stays. It
     * reads only client_id and user_id, so it works on a connection not saved yet.
     *
     * @internal
     */
    public function revokeTokens(): void
    {
        $tokens = Passport::token()->newQuery()->where('client_id', $this->client_id)->where('user_id', $this->user_id);

        Passport::refreshToken()->newQuery()->whereIn('access_token_id', (clone $tokens)->select('id'))->update(['revoked' => true]);
        $tokens->update(['revoked' => true]);
        Passport::authCode()->newQuery()->where('client_id', $this->client_id)->where('user_id', $this->user_id)->update(['revoked' => true]);
    }
}
