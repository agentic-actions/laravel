<?php

namespace Tests\Fixtures\Mcp\Stores;

use AgenticActions\Contracts\ListsTenants;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Workbench\App\Models\Team;

/**
 * The person's teams as stores, in id order, each at <slug>.shop.test with its slug as an alias. Tests set a team's
 * role, extra aliases, unavailability, and extra values the app might list by mistake; it counts its calls.
 */
final class StoreDirectory implements ListsTenants
{
    /**
     * The person's role by team id; "owner" when unset.
     *
     * @var array<int, string>
     */
    public static array $roles = [];

    /**
     * Extra aliases by team id.
     *
     * @var array<int, list<string>>
     */
    public static array $aliases = [];

    /**
     * Unavailable teams by id, with the reason.
     *
     * @var array<int, string>
     */
    public static array $unavailable = [];

    /**
     * Values listed after the person's teams, as an app might by mistake.
     *
     * @var list<mixed>
     */
    public static array $extra = [];

    /**
     * How many times tenants() was asked.
     */
    public static int $asked = 0;

    /**
     * Forget every test's settings.
     */
    public static function reset(): void
    {
        self::$roles = self::$aliases = self::$unavailable = self::$extra = [];
        self::$asked = 0;
    }

    /**
     * The person's teams, then the extras.
     */
    public function tenants(Authenticatable $person): iterable
    {
        self::$asked++;

        $teams = Team::query()
            ->whereIn('id', Team::query()->getConnection()->table('team_user')->where('user_id', $person->getAuthIdentifier())->pluck('team_id'))
            ->orderBy('id')
            ->get();

        return [...$teams->all(), ...self::$extra];
    }

    /**
     * The team as a store.
     */
    public function describe(Model $tenant, Authenticatable $person): array
    {
        $id = (int) $tenant->getKey();

        return [
            'name' => (string) $tenant->getAttribute('name'),
            'handle' => $tenant->getAttribute('slug').'.shop.test',
            'aliases' => [(string) $tenant->getAttribute('slug'), ...(self::$aliases[$id] ?? [])],
            'details' => ['role' => self::$roles[$id] ?? 'owner'],
            'available' => ! isset(self::$unavailable[$id]),
            ...(isset(self::$unavailable[$id]) ? ['reason' => self::$unavailable[$id]] : []),
        ];
    }
}
