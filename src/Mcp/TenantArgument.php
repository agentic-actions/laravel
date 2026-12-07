<?php

namespace AgenticActions\Mcp;

use AgenticActions\ActionContext;
use AgenticActions\OAuth\McpConnection;
use AgenticActions\Security\TokenCheck;
use AgenticActions\Tenancy\Directory;
use AgenticActions\Tenancy\Listing;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Laravel\Passport\AccessToken;

/**
 * The tenant one base-path request may act in, when mcp.tenant_argument is set: the tenants of the person's directory
 * for a connection to all of them, or the one a tenant grant names (a narrowed connection), which never searches the
 * directory by the value a call sends. Built for one request, from the credential's grants and the directory, and
 * asked again on every request, so a person removed from a tenant loses it on their next call.
 *
 * @internal
 */
final class TenantArgument
{
    /**
     * The most tenants a question names before pointing at the list tool.
     */
    public const CHOICES = 10;

    /**
     * Create it for one request.
     *
     * @param  list<Listing>  $listings  the tenants this connection may name: the directory's, the bound one, or none
     * @param  bool  $narrowed  whether a tenant grant binds the connection to one tenant
     * @param  Listing|null  $bound  that tenant while it is still available
     */
    private function __construct(
        public readonly array $listings,
        public readonly bool $narrowed,
        public readonly ?Listing $bound,
        private readonly string $locale,
    ) {}

    /**
     * The argument's name while the base path serves tenant-scoped actions, else null: mcp.tenant_argument with a
     * tenant model and a directory.
     */
    public static function name(): ?string
    {
        $name = config('agentic-actions.mcp.tenant_argument');

        return is_string($name) && $name !== '' && Directory::configured() ? $name : null;
    }

    /**
     * The package's tool that lists the tenants: "list-" and the argument's plural, as kebab-case.
     */
    public static function listTool(): string
    {
        return 'list-'.Str::kebab(Str::plural((string) self::name()));
    }

    /**
     * The tenants this request's credential may name. A credential with two tenant grants, or one whose tenant is gone,
     * no longer the person's, or unavailable, may name none. A credential with no tenant grant names every directory
     * tenant when it is an OAuth connection (its consent chose every tenant), or with mcp.sanctum_all_tenants on.
     */
    public static function for(Authenticatable $actor, string $locale): self
    {
        $grants = app(TokenCheck::class)->capture(ActionContext::mcp($actor, null, $locale)) ?? [];
        $prefix = (string) config('agentic-actions.abilities.tenant');
        $bound = $prefix === '' ? [] : array_values(array_map(fn (string $grant): string => substr($grant, strlen($prefix)), array_filter($grants, fn (string $grant): bool => str_starts_with($grant, $prefix))));
        $directory = app(Directory::class)->for($actor);

        $token = method_exists($actor, 'currentAccessToken') ? $actor->currentAccessToken() : null;

        // A connection approved for one tenant stays narrowed when its grants no longer name it: it then reaches none.
        $connection = $token instanceof AccessToken && $actor instanceof Model ? McpConnection::of($token, $actor) : null;
        $tenanted = $connection instanceof McpConnection && $connection->getAttribute('tenant_type') !== null;

        if ($bound !== [] || $tenanted) {
            $listing = count($bound) === 1 ? array_values(array_filter($directory, fn (Listing $listing): bool => $listing->key() === $bound[0]))[0] ?? null : null;

            return new self($listing === null ? [] : [$listing], true, $listing, $locale);
        }

        $all = $connection !== null || config('agentic-actions.mcp.sanctum_all_tenants') === true;

        return new self($all ? $directory : [], false, null, $locale);
    }

    /**
     * The tenants a call may run in now.
     *
     * @return list<Listing>
     */
    public function available(): array
    {
        return array_values(array_filter($this->listings, fn (Listing $listing): bool => $listing->available));
    }

    /**
     * The tenant a call's value names, or the sentence that answers it instead: a narrowed connection's own tenant when
     * the value is absent or names it; else the one tenant the value matches; else, with no value, the only available
     * tenant, or a question naming them.
     */
    public function resolve(mixed $value): Listing|string
    {
        if ($value !== null && ! is_string($value)) {
            return $this->line('tenant_text');
        }

        $value = is_string($value) && trim($value) !== '' ? $value : null;

        if ($this->narrowed) {
            return match (true) {
                $this->bound === null => $this->line('tenant_unavailable'),
                ! $this->bound->available => $this->unusable($this->bound),
                $value === null, Directory::match($value, [$this->bound]) instanceof Listing => $this->bound,
                default => $this->line('tenant_bound', ['tenant' => $this->bound->name]),
            };
        }

        if ($value !== null) {
            $match = Directory::match($value, $this->listings);

            return match (true) {
                $match === null => $this->line('tenant_unknown', ['value' => self::quoted($value)]),
                is_array($match) => $this->line('tenant_ambiguous', ['value' => self::quoted($value), 'choices' => $this->choices($match)]),
                ! $match->available => $this->unusable($match),
                default => $match,
            };
        }

        $available = $this->available();

        return match (count($available)) {
            0 => $this->line('tenant_none'),
            1 => $available[0],
            default => $this->line(count($available) > self::CHOICES ? 'tenant_question_more' : 'tenant_question', ['choices' => $this->choices(array_slice($available, 0, self::CHOICES))]),
        };
    }

    /**
     * A line of the mcp group in the request's locale, with the argument, its plural and the list tool filled in.
     *
     * @param  array<string, string|int>  $replace
     */
    public function line(string $key, array $replace = []): string
    {
        return self::translate($key, $replace, $this->locale);
    }

    /**
     * A line of the mcp group in a locale, with the argument, its plural and the list tool filled in.
     *
     * @param  array<string, string|int>  $replace
     */
    public static function translate(string $key, array $replace, string $locale): string
    {
        return (string) trans("agentic-actions::mcp.{$key}", [...self::replacements(), ...$replace], $locale);
    }

    /**
     * A counted line of the mcp group in the request's locale, its form chosen by the count.
     */
    public function counted(string $key, int $count): string
    {
        return (string) trans_choice("agentic-actions::mcp.{$key}", $count, self::replacements(), $this->locale);
    }

    /**
     * The argument, its plural and the list tool, as every line of the group may name them.
     *
     * @return array<string, string>
     */
    private static function replacements(): array
    {
        $name = (string) self::name();

        return ['argument' => $name, 'plural' => Str::plural($name), 'list' => self::listTool()];
    }

    /**
     * Why a tenant the person is in cannot be used now: the directory's reason, or the package's line, naming it.
     */
    public function unusable(Listing $listing): string
    {
        return $listing->reason === null
            ? $this->line('tenant_unusable', ['tenant' => $listing->name])
            : $this->line('in_tenant', ['tenant' => $listing->name, 'sentence' => $listing->reason]);
    }

    /**
     * The tenants as a question names them: "name" (address), joined.
     *
     * @param  list<Listing>  $listings
     */
    private function choices(array $listings): string
    {
        return implode(', ', array_map(fn (Listing $listing): string => $this->line('choice', ['name' => $listing->name, 'address' => $listing->handle]), $listings));
    }

    /**
     * A value a call sent, cleaned and cut short, for a sentence that repeats it.
     */
    private static function quoted(string $value): string
    {
        return mb_substr(Directory::normalise($value), 0, 60);
    }
}
