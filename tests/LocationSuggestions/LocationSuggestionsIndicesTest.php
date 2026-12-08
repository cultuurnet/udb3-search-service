<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\LocationSuggestions;

use PHPUnit\Framework\TestCase;

final class LocationSuggestionsIndicesTest extends TestCase
{
    /**
     * @test
     * @dataProvider provideIndexNames
     */
    public function it_finds_an_addresses_index_for_the_schema(array $indexNames, bool $expected): void
    {
        $this->assertSame(
            $expected,
            LocationSuggestionsIndices::containsAddressesIndexForSchema($indexNames, 'abc')
        );
    }

    public function provideIndexNames(): array
    {
        return [
            'same schema' => [['location_suggestions_addresses_vabc_20261208120000'], true],
            'same schema next to the places' => [['location_suggestions_places_vabc', 'location_suggestions_addresses_vabc_20261208120000'], true],
            'other schema' => [['location_suggestions_addresses_vdef_20261208120000'], false],
            'schema that starts with the same characters' => [['location_suggestions_addresses_vabcd_20261208120000'], false],
            'only the places' => [['location_suggestions_places_vabc'], false],
            'no index' => [[], false],
        ];
    }

    /**
     * @test
     * @dataProvider providePlacesIndexNames
     */
    public function it_finds_a_places_index_for_the_schema(array $indexNames, bool $expected): void
    {
        $this->assertSame(
            $expected,
            LocationSuggestionsIndices::containsPlacesIndexForSchema($indexNames, 'abc')
        );
    }

    public function providePlacesIndexNames(): array
    {
        return [
            'same schema' => [['location_suggestions_places_vabc_20261208120000'], true],
            'same schema next to the addresses' => [['location_suggestions_addresses_vabc_20261208120000', 'location_suggestions_places_vabc_20261208120000'], true],
            'other schema' => [['location_suggestions_places_vdef_20261208120000'], false],
            'schema that starts with the same characters' => [['location_suggestions_places_vabcd_20261208120000'], false],
            'only the addresses' => [['location_suggestions_addresses_vabc_20261208120000'], false],
            'no index' => [[], false],
        ];
    }
}
