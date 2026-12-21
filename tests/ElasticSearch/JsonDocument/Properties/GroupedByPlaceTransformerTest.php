<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\ElasticSearch\JsonDocument\Properties;

use CultuurNet\UDB3\Search\ElasticSearch\Client\ElasticSearchClient;
use CultuurNet\UDB3\Search\ElasticSearch\Client\ElasticSearchRequestFailed;
use CultuurNet\UDB3\Search\ElasticSearch\PathEndIdUrlParser;
use CultuurNet\UDB3\Search\Json;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class GroupedByPlaceTransformerTest extends TestCase
{
    private const LOCATION_ID = 'a6f7f2c4-3b6e-4b8a-9a62-6c1a8f0e1b11';
    private const STATION_ID = 'b1c2d3e4-5f60-4a7b-8c9d-0e1f2a3b4c22';
    private const DUPLICATE_ID = 'c3d4e5f6-0718-4293-a4b5-c6d7e8f9a033';
    private const DELETED_ID = 'd4e5f607-1829-43a4-b5c6-d7e8f9a0b144';
    private const NO_GEO_ID = 'e5f60718-293a-44b5-c6d7-e8f9a0b1c255';
    private const UNKNOWN_ID = 'f6071829-3a4b-45c6-d7e8-f9a0b1c2d366';
    private const NEW_ID = '07182930-4a5b-46c7-88e9-a0b1c2d3e477';

    /**
     * @var ElasticSearchClient&MockObject
     */
    private ElasticSearchClient $elasticSearchClient;

    private GroupedByPlaceTransformer $transformer;

    protected function setUp(): void
    {
        $places = [
            self::LOCATION_ID => $this->indexedPlace(self::LOCATION_ID, 'Jeugdhuis', 50.88, 4.70),
            self::STATION_ID => $this->indexedPlace(self::STATION_ID, 'Station Leuven', 50.8814, 4.7157),
            self::DUPLICATE_ID => $this->indexedPlace(
                self::DUPLICATE_ID,
                'Station',
                50.88,
                4.71,
                ['duplicateOf' => $this->iri(self::STATION_ID)]
            ),
            self::DELETED_ID => ['workflowStatus' => 'DELETED'] +
                $this->indexedPlace(self::DELETED_ID, 'Oud station', 50.87, 4.72),
            self::NO_GEO_ID => [
                '@id' => $this->iri(self::NO_GEO_ID),
                'name' => ['nl' => 'Zonder adres'],
                'workflowStatus' => 'READY_FOR_VALIDATION',
                'originalEncodedJsonLd' => '{}',
            ],
        ];

        // A place created during a migration only exists behind the write alias.
        $placesByIndex = [
            'udb3_core_read' => $places,
            'udb3_core_write' => $places + [
                self::NEW_ID => $this->indexedPlace(self::NEW_ID, 'Nieuwe halte', 50.86, 4.69),
            ],
        ];

        $this->elasticSearchClient = $this->createMock(ElasticSearchClient::class);
        $this->elasticSearchClient->method('mget')
            ->willReturnCallback(
                fn (array $params): array => [
                    'docs' => array_map(
                        fn (string $id): array => isset($placesByIndex[$params['index']][$id])
                            ? ['_id' => $id, 'found' => true, '_source' => $placesByIndex[$params['index']][$id]]
                            : ['_id' => $id, 'found' => false],
                        $params['body']['ids']
                    ),
                ]
            );

        $this->transformer = new GroupedByPlaceTransformer(
            $this->elasticSearchClient,
            'udb3_core_read',
            'udb3_core_write',
            new PathEndIdUrlParser()
        );
    }

    /**
     * @test
     */
    public function it_adds_the_location_from_the_event(): void
    {
        $this->elasticSearchClient->expects($this->never())->method('mget');

        $result = $this->transformer->transform(
            ['location' => $this->eventLocation(self::LOCATION_ID, 'Jeugdhuis', 50.88, 4.70)]
        );

        $this->assertEquals(
            [
                $this->entry(self::LOCATION_ID, 'Jeugdhuis', 50.88, 4.70, 'location'),
            ],
            $result['groupedByPlace']
        );
    }

    /**
     * @test
     */
    public function it_adds_the_departure_places_from_the_index_in_one_request_and_merges_the_roles_of_a_place(): void
    {
        $this->elasticSearchClient->expects($this->once())
            ->method('mget')
            ->with($this->callback(
                fn (array $params): bool => $params['index'] === 'udb3_core_read'
                    && $params['body']['ids'] === [self::STATION_ID, self::LOCATION_ID]
            ));

        $result = $this->transformer->transform([
            'location' => $this->eventLocation(self::LOCATION_ID, 'Jeugdhuis', 50.88, 4.70),
            'departurePlaces' => [$this->iri(self::STATION_ID), $this->iri(self::LOCATION_ID)],
        ]);

        $this->assertEquals(
            [
                $this->entry(self::LOCATION_ID, 'Jeugdhuis', 50.88, 4.70, 'location', 'departure'),
                $this->entry(self::STATION_ID, 'Station Leuven', 50.8814, 4.7157, 'departure'),
            ],
            $result['groupedByPlace']
        );
    }

    /**
     * @test
     */
    public function it_replaces_a_duplicate_departure_place_by_its_canonical_place_and_adds_it_once(): void
    {
        $result = $this->transformer->transform([
            'departurePlaces' => [$this->iri(self::DUPLICATE_ID), $this->iri(self::STATION_ID)],
        ]);

        $this->assertEquals(
            [
                $this->entry(self::STATION_ID, 'Station Leuven', 50.8814, 4.7157, 'departure'),
            ],
            $result['groupedByPlace']
        );
    }

    /**
     * @test
     */
    public function it_looks_up_the_canonical_place_of_a_duplicate_when_it_is_not_a_departure_place_itself(): void
    {
        $result = $this->transformer->transform([
            'departurePlaces' => [$this->iri(self::DUPLICATE_ID)],
        ]);

        $this->assertEquals(
            [
                $this->entry(self::STATION_ID, 'Station Leuven', 50.8814, 4.7157, 'departure'),
            ],
            $result['groupedByPlace']
        );
    }

    /**
     * @test
     */
    public function it_skips_departure_places_that_are_deleted_unknown_or_without_coordinates(): void
    {
        $result = $this->transformer->transform([
            'departurePlaces' => [$this->iri(self::DELETED_ID), $this->iri(self::UNKNOWN_ID), $this->iri(self::NO_GEO_ID)],
        ]);

        $this->assertArrayNotHasKey('groupedByPlace', $result);
    }

    /**
     * @test
     */
    public function it_skips_a_duplicate_departure_place_whose_canonical_place_is_not_found(): void
    {
        $orphanId = '18293a4b-5c6d-47e8-99fa-b1c2d3e4f588';

        $elasticSearchClient = $this->createMock(ElasticSearchClient::class);
        $elasticSearchClient->method('mget')
            ->willReturnCallback(
                fn (array $params): array => [
                    'docs' => array_map(
                        fn (string $id): array => $id === $orphanId
                            ? [
                                '_id' => $id,
                                'found' => true,
                                '_source' => $this->indexedPlace(
                                    $orphanId,
                                    'Wees',
                                    50.85,
                                    4.68,
                                    ['duplicateOf' => $this->iri(self::UNKNOWN_ID)]
                                ),
                            ]
                            : ['_id' => $id, 'found' => false],
                        $params['body']['ids']
                    ),
                ]
            );

        $transformer = new GroupedByPlaceTransformer(
            $elasticSearchClient,
            'udb3_core_read',
            'udb3_core_write',
            new PathEndIdUrlParser()
        );

        $result = $transformer->transform(['departurePlaces' => [$this->iri($orphanId)]]);

        $this->assertArrayNotHasKey('groupedByPlace', $result);
    }

    /**
     * @test
     */
    public function it_wraps_a_location_name_that_is_a_string_in_the_main_language(): void
    {
        $result = $this->transformer->transform([
            'mainLanguage' => 'fr',
            'location' => ['name' => 'Maison des jeunes'] + $this->eventLocation(self::LOCATION_ID, '', 50.88, 4.70),
        ]);

        $this->assertEquals(['fr' => 'Maison des jeunes'], $result['groupedByPlace'][0]['name']);
    }

    /**
     * @test
     */
    public function it_looks_up_a_departure_place_that_is_not_behind_the_read_alias_on_the_write_alias(): void
    {
        $result = $this->transformer->transform([
            'departurePlaces' => [$this->iri(self::STATION_ID), $this->iri(self::NEW_ID)],
        ]);

        $this->assertEquals(
            [
                $this->entry(self::STATION_ID, 'Station Leuven', 50.8814, 4.7157, 'departure'),
                $this->entry(self::NEW_ID, 'Nieuwe halte', 50.86, 4.69, 'departure'),
            ],
            $result['groupedByPlace']
        );
    }

    /**
     * @test
     */
    public function it_looks_up_the_departure_places_on_the_write_alias_when_the_read_alias_fails(): void
    {
        $station = $this->indexedPlace(self::STATION_ID, 'Station Leuven', 50.8814, 4.7157);

        $elasticSearchClient = $this->createMock(ElasticSearchClient::class);
        $elasticSearchClient->method('mget')
            ->willReturnCallback(
                function (array $params) use ($station): array {
                    if ($params['index'] === 'udb3_core_read') {
                        throw new ElasticSearchRequestFailed('no such index [udb3_core_read]', 404, []);
                    }
                    return ['docs' => [['_id' => self::STATION_ID, 'found' => true, '_source' => $station]]];
                }
            );

        $transformer = new GroupedByPlaceTransformer(
            $elasticSearchClient,
            'udb3_core_read',
            'udb3_core_write',
            new PathEndIdUrlParser()
        );

        $result = $transformer->transform(['departurePlaces' => [$this->iri(self::STATION_ID)]]);

        $this->assertEquals(
            [
                $this->entry(self::STATION_ID, 'Station Leuven', 50.8814, 4.7157, 'departure'),
            ],
            $result['groupedByPlace']
        );
    }

    /**
     * @test
     */
    public function it_fails_when_the_write_alias_fails_too(): void
    {
        $elasticSearchClient = $this->createMock(ElasticSearchClient::class);
        $elasticSearchClient->method('mget')
            ->willThrowException(new ElasticSearchRequestFailed('cluster unavailable', 503, []));

        $transformer = new GroupedByPlaceTransformer(
            $elasticSearchClient,
            'udb3_core_read',
            'udb3_core_write',
            new PathEndIdUrlParser()
        );

        $this->expectException(ElasticSearchRequestFailed::class);

        $transformer->transform(['departurePlaces' => [$this->iri(self::STATION_ID)]]);
    }

    /**
     * @test
     */
    public function it_skips_a_location_without_coordinates(): void
    {
        $result = $this->transformer->transform([
            'location' => [
                '@id' => $this->iri('00000000-0000-0000-0000-000000000000'),
                'name' => ['nl' => 'Online'],
            ],
        ]);

        $this->assertArrayNotHasKey('groupedByPlace', $result);
    }

    private function iri(string $id): string
    {
        return 'https://io.uitdatabank.dev/places/' . $id;
    }

    private function eventLocation(string $id, string $name, float $latitude, float $longitude): array
    {
        return [
            '@id' => $this->iri($id),
            'name' => ['nl' => $name],
            'geo' => ['latitude' => $latitude, 'longitude' => $longitude],
        ];
    }

    private function indexedPlace(
        string $id,
        string $name,
        float $latitude,
        float $longitude,
        array $jsonLd = []
    ): array {
        return [
            '@id' => $this->iri($id),
            'name' => ['nl' => $name],
            'geo_point' => ['lat' => $latitude, 'lon' => $longitude],
            'workflowStatus' => 'READY_FOR_VALIDATION',
            'originalEncodedJsonLd' => Json::encode(['@id' => $this->iri($id)] + $jsonLd),
        ];
    }

    private function entry(
        string $id,
        string $name,
        float $latitude,
        float $longitude,
        string ...$roles
    ): array {
        return [
            'id' => $id,
            '@id' => $this->iri($id),
            'name' => ['nl' => $name],
            'geo_point' => ['lat' => $latitude, 'lon' => $longitude],
            'roles' => $roles,
        ];
    }
}
