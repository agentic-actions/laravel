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

/**
 * A listing for a team of this key with this name and handle.
 *
 * @param  list<string>  $aliases
 */
function namedListing(int $key, string $name, string $handle, array $aliases = []): Listing
{
    return new Listing((new Team)->forceFill(['id' => $key]), $name, $handle, $aliases, [], true, null);
}

it('lets an exact name win over another tenant whose name it begins', function (string $value) {
    $bread = namedListing(1, 'Bread', 'bread.shop.test');
    $butter = namedListing(2, 'Bread & Butter', 'bread-butter.shop.test');

    expect(Directory::match($value, [$bread, $butter]))->toBe($bread)
        ->and(Directory::match($value, [$butter, $bread]))->toBe($bread);
})->with(['the name' => 'Bread', 'another case' => 'bread', 'extra spaces' => '  BREAD ']);

it('still names a tenant by a unique prefix when nothing matches exactly, and answers both when the prefix fits two', function () {
    $bread = namedListing(1, 'Bread', 'bread.shop.test');
    $butter = namedListing(2, 'Bread & Butter', 'bread-butter.shop.test');

    expect(Directory::match('Bread &', [$bread, $butter]))->toBe($butter)
        ->and(Directory::match('Bre', [$bread, $butter]))->toBe([$bread, $butter]);
});

it('answers both when one tenant\'s name is exactly another\'s address', function () {
    $mine = namedListing(1, 'Acme', 'acme.shop.test');
    $theirs = namedListing(2, 'acme.shop.test', 'impostor.shop.test');

    expect(Directory::match('acme.shop.test', [$mine, $theirs]))->toBe([$mine, $theirs])
        ->and(Directory::match('https://www.acme.shop.test/', [$mine, $theirs]))->toBe([$mine, $theirs]);
});
