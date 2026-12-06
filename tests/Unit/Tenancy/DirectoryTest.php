<?php

use AgenticActions\Tenancy\Directory;
use AgenticActions\Tenancy\Listing;
use Workbench\App\Models\Team;

/**
 * A listing for a team of this key, named as describe() would leave it with no name and no handle: by its key.
 */
function keyedListing(int $key): Listing
{
    $team = (new Team)->forceFill(['id' => $key]);

    return new Listing($team, (string) $key, (string) $key, [], [], true, null);
}

it('matches a key that stands in for a missing handle exactly, never as the prefix of a longer key', function () {
    $one = keyedListing(1);
    $twelve = keyedListing(12);

    expect(Directory::match('1', [$one, $twelve]))->toBe($one)
        ->and(Directory::match('12', [$one, $twelve]))->toBe($twelve);
});
