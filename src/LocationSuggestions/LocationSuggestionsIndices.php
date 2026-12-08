<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\LocationSuggestions;

/**
 * The names of the location suggestion indices. They only matter to this code, so they are not configurable.
 * The read alias, which the endpoint searches, can span more than one kind of index.
 */
final readonly class LocationSuggestionsIndices
{
    // Rebuilt by every address import, which only replaces and deletes indices with this prefix.
    public const ADDRESSES_PREFIX = 'location_suggestions_addresses_v';

    // Filled once and then updated per place, so an address import never loses places.
    public const PLACES_PREFIX = 'location_suggestions_places_v';

    // The live place updates write here, so they always land in the places index that is being filled or used.
    public const PLACES_WRITE_ALIAS = 'location_suggestions_places_write';

    public static function addressesPrefixForSchema(string $schemaVersion): string
    {
        return self::ADDRESSES_PREFIX . $schemaVersion . '_';
    }

    public static function placesPrefixForSchema(string $schemaVersion): string
    {
        return self::PLACES_PREFIX . $schemaVersion . '_';
    }

    /**
     * @param string[] $indexNames
     */
    public static function containsAddressesIndexForSchema(array $indexNames, string $schemaVersion): bool
    {
        return self::containsIndexStartingWith($indexNames, self::addressesPrefixForSchema($schemaVersion));
    }

    /**
     * @param string[] $indexNames
     */
    public static function containsPlacesIndexForSchema(array $indexNames, string $schemaVersion): bool
    {
        return self::containsIndexStartingWith($indexNames, self::placesPrefixForSchema($schemaVersion));
    }

    /**
     * @param string[] $indexNames
     */
    private static function containsIndexStartingWith(array $indexNames, string $prefix): bool
    {
        foreach ($indexNames as $indexName) {
            if (str_starts_with($indexName, $prefix)) {
                return true;
            }
        }
        return false;
    }
}
