<?php

namespace AgenticActions\Tenancy;

use AgenticActions\Approvals\ApprovalCard;
use AgenticActions\Contracts\ListsTenants;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use LogicException;
use Normalizer;
use WeakMap;

/**
 * A person's tenants as the base MCP path reads them, from the app's ListsTenants: only instances of tenant.model,
 * each once, each the person passes membership for, with cleaned text. Built once per person per HTTP request, and the
 * only place a tenant is matched by what a person or a model typed.
 *
 * @internal
 */
final class Directory
{
    /**
     * Keys list-stores writes itself, which a detail never replaces.
     */
    private const RESERVED = ['name', 'address', 'available', 'reason'];

    /**
     * The longest name or address a sentence quotes.
     */
    private const QUOTED = 80;

    /**
     * The longest reason a sentence carries.
     */
    private const REASON = 160;

    /**
     * Each person's listings, by actor key, for each request still in memory.
     *
     * @var WeakMap<Request, array<string, list<Listing>>>
     */
    private WeakMap $listings;

    /**
     * Create the directory.
     */
    public function __construct()
    {
        $this->listings = new WeakMap;
    }

    /**
     * Whether tenant.directory names a class, and tenant.model a model.
     */
    public static function configured(): bool
    {
        $class = config('agentic-actions.tenant.directory');

        return is_string($class) && $class !== '' && is_string(config('agentic-actions.tenant.model'));
    }

    /**
     * The person's listings, in the directory's order.
     *
     * @return list<Listing>
     */
    public function for(Authenticatable $person): array
    {
        $key = ($person instanceof Model ? $person->getMorphClass() : $person::class).':'.$person->getAuthIdentifier();
        $request = request();
        $known = $this->listings[$request] ?? [];

        if (! isset($known[$key])) {
            $known[$key] = $this->build($person);
            $this->listings[$request] = $known;
        }

        return $known[$key];
    }

    /**
     * The listing among these that a value names: one listing, a list of two or more (ambiguous), or null. An exact
     * identifier (name, handle, alias or key) wins over a prefix: one exact hit is the tenant, two or more are
     * ambiguous, and only when nothing matches exactly does a unique prefix of a name, handle or alias (never the key)
     * name one. A value that names two tenants the same way is ambiguous, so no tenant's name can take over another's
     * address.
     *
     * @param  list<Listing>  $among
     * @return Listing|list<Listing>|null
     */
    public static function match(string $value, array $among): Listing|array|null
    {
        $needle = self::normalise($value);

        if ($needle === '') {
            return null;
        }

        $found = array_values(array_filter($among, fn (Listing $listing): bool => in_array($needle, $listing->identifiers(), true)));

        if ($found === []) {
            $found = array_values(array_filter($among, function (Listing $listing) use ($needle): bool {
                foreach ($listing->prefixable() as $identifier) {
                    if (str_starts_with($identifier, $needle)) {
                        return true;
                    }
                }

                return false;
            }));
        }

        return match (count($found)) {
            0 => null,
            1 => $found[0],
            default => $found,
        };
    }

    /**
     * One form for a name or an address, applied to both sides: trimmed; an address loses its scheme, path, "www."
     * and trailing dot; NFKC; lowercase; the Arabic tatweel, short vowels and hamza forms of alef folded away.
     */
    public static function normalise(string $value): string
    {
        $value = trim(ApprovalCard::text($value));

        if (class_exists(Normalizer::class)) {
            $value = (string) Normalizer::normalize($value, Normalizer::FORM_KC);
        }

        $value = mb_strtolower(trim($value));

        // An address: a scheme, or one word holding a dot. Its path, a leading www. and the root's dot go.
        if (preg_match('#^[a-z][a-z0-9+.-]*://#', $value) === 1 || preg_match('#^[^\s/]+\.[^\s/]+(/.*)?$#u', $value) === 1) {
            $value = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $value);
            $value = explode('/', $value, 2)[0];
            $value = explode('?', $value, 2)[0];
            $value = (string) preg_replace('#^www\.#', '', rtrim($value, '.'));
        }

        $value = (string) preg_replace('/[\x{0640}\x{064B}-\x{065F}\x{0670}]/u', '', $value);
        $value = strtr($value, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا']);

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * A name or address as the sentences quote it: no double quote of any kind, so it cannot close the quote around
     * it, and short.
     */
    private static function quotable(string $value): string
    {
        return trim(mb_substr(trim((string) preg_replace('/["\x{201C}\x{201D}\x{201E}\x{201F}\x{00AB}\x{00BB}\x{2033}\x{FF02}]/u', "'", $value)), 0, self::QUOTED));
    }

    /**
     * Ask the app, then keep what the package may offer.
     *
     * @return list<Listing>
     */
    private function build(Authenticatable $person): array
    {
        $class = config('agentic-actions.tenant.directory');
        $model = config('agentic-actions.tenant.model');

        if (! is_string($class) || $class === '' || ! is_string($model) || $model === '') {
            return [];
        }

        $directory = app($class);

        if (! $directory instanceof ListsTenants) {
            throw new LogicException("[{$class}] must implement ".ListsTenants::class.'.');
        }

        $listings = [];

        foreach ($directory->tenants($person) as $tenant) {
            if (! $tenant instanceof $model || ! $tenant instanceof Model || isset($listings[(string) $tenant->getKey()])) {
                continue;
            }

            if (! Tenants::member($person, $tenant, null)) {
                continue;
            }

            $listings[(string) $tenant->getKey()] = self::listing($tenant, $directory->describe($tenant, $person));
        }

        return array_values($listings);
    }

    /**
     * One tenant's listing from describe(), every text cleaned. A blank name reads as the handle, a blank handle as the
     * key.
     *
     * @param  array<array-key, mixed>  $described
     */
    private static function listing(Model $tenant, array $described): Listing
    {
        $text = fn (mixed $value): string => is_scalar($value) ? ApprovalCard::text((string) $value) : '';
        $handle = self::quotable($text($described['handle'] ?? ''));
        $handle = $handle === '' ? (string) $tenant->getKey() : $handle;
        $name = self::quotable($text($described['name'] ?? ''));
        $details = [];

        foreach ((array) ($described['details'] ?? []) as $key => $value) {
            if (is_string($key) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) === 1 && ! in_array($key, self::RESERVED, true) && ($value === null || is_scalar($value))) {
                $details[$key] = is_string($value) ? ApprovalCard::text($value) : $value;
            }
        }

        $reason = mb_substr($text($described['reason'] ?? ''), 0, self::REASON);

        return new Listing(
            $tenant,
            $name === '' ? $handle : $name,
            $handle,
            array_values(array_filter(array_map($text, (array) ($described['aliases'] ?? [])), fn (string $alias): bool => $alias !== '')),
            $details,
            ($described['available'] ?? true) === true,
            $reason === '' ? null : $reason,
        );
    }
}
