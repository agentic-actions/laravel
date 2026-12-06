<?php

namespace AgenticActions\Tenancy;

use Illuminate\Database\Eloquent\Model;

/**
 * One tenant of a person's directory, as the person reads it: cleaned text only.
 *
 * @internal
 */
final class Listing
{
    /**
     * Create a listing.
     *
     * @param  list<string>  $aliases
     * @param  array<string, scalar|null>  $details
     */
    public function __construct(
        public readonly Model $tenant,
        public readonly string $name,
        public readonly string $handle,
        public readonly array $aliases,
        public readonly array $details,
        public readonly bool $available,
        public readonly ?string $reason,
    ) {}

    /**
     * The tenant's primary key as text, the form a tenant grant names it in.
     */
    public function key(): string
    {
        return (string) $this->tenant->getKey();
    }

    /**
     * Every identifier the person may name it by, normalised: name, handle, aliases and key.
     *
     * @return list<string>
     */
    public function identifiers(): array
    {
        return array_values(array_unique(array_filter(
            array_map(Directory::normalise(...), [$this->name, $this->handle, ...$this->aliases, $this->key()]),
            fn (string $identifier): bool => $identifier !== '',
        )));
    }

    /**
     * The identifiers a prefix may match: every one but the key, also where the key stands in for a missing handle or
     * name, so "1" never reads as "12".
     *
     * @return list<string>
     */
    public function prefixable(): array
    {
        $key = Directory::normalise($this->key());

        return array_values(array_unique(array_filter(
            array_map(Directory::normalise(...), [$this->name, $this->handle, ...$this->aliases]),
            fn (string $identifier): bool => $identifier !== '' && $identifier !== $key,
        )));
    }

    /**
     * The listing as list-stores returns it: name, address, the details, availability and the reason when unavailable.
     *
     * @return array<string, scalar|null>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'address' => $this->handle,
            ...$this->details,
            'available' => $this->available,
            ...($this->available || $this->reason === null ? [] : ['reason' => $this->reason]),
        ];
    }
}
