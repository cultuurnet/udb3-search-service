<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\Http;

use CultuurNet\UDB3\Search\ElasticSearch\Client\ElasticSearchClient;
use CultuurNet\UDB3\Search\Json;
use CultuurNet\UDB3\Search\UnsupportedParameterValue;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class LocationSuggestionsControllerTest extends TestCase
{
    /**
     * @var ElasticSearchClient&MockObject
     */
    private $client;

    private LocationSuggestionsController $controller;

    protected function setUp(): void
    {
        $this->client = $this->createMock(ElasticSearchClient::class);
        $this->controller = new LocationSuggestionsController($this->client, 'location_suggestions_read');
    }

    /**
     * @test
     */
    public function it_returns_the_suggestions_for_the_search_text(): void
    {
        $this->client->expects($this->once())
            ->method('search')
            ->with([
                'index' => 'location_suggestions_read',
                'search_type' => 'dfs_query_then_fetch',
                'body' => [
                    'size' => 10,
                    'query' => [
                        'function_score' => [
                            'query' => [
                                'bool' => [
                                    'must' => [['match_bool_prefix' => ['search_text' => ['query' => 'lentedreef leuv', 'operator' => 'and']]]],
                                    'should' => [['match' => ['name' => ['query' => 'lentedreef leuv', 'boost' => 10]]]],
                                    'filter' => [['terms' => ['type' => ['street', 'municipality', 'submunicipality', 'place']]]],
                                ],
                            ],
                            'field_value_factor' => ['field' => 'address_count', 'modifier' => 'log1p', 'factor' => 0.5, 'missing' => 1],
                            'boost_mode' => 'multiply',
                        ],
                    ],
                ],
            ])
            ->willReturn(['hits' => ['hits' => [
                ['_source' => [
                    'type' => 'street',
                    'label' => 'Lentedreef, 3010 Kessel-Lo',
                    'search_text' => 'Lentedreef 3010 Kessel-Lo Leuven',
                    'location' => ['lat' => 50.88943, 'lon' => 4.72002],
                ]],
            ]]]);

        $response = ($this->controller)($this->request('lentedreef leuv'));

        $this->assertSame(
            ['member' => [
                [
                    'type' => 'street',
                    'label' => 'Lentedreef, 3010 Kessel-Lo',
                    'searchFilter' => ['coordinates' => '50.88943,4.72002'],
                ],
            ]],
            Json::decodeAssociatively((string) $response->getBody())
        );
    }

    /**
     * @test
     * @dataProvider provideSearchTexts
     * @param list<string> $expectedTypes
     */
    public function it_matches_a_trailing_number_whole_and_only_suggests_addresses_when_a_number_is_typed(
        string $searchText,
        string $expectedMatchType,
        array $expectedTypes
    ): void {
        $this->client->expects($this->once())
            ->method('search')
            ->with($this->callback(
                fn (array $params): bool => $params['body']['query']['function_score']['query']['bool'] === [
                    'must' => [[$expectedMatchType => ['search_text' => ['query' => $searchText, 'operator' => 'and']]]],
                    'should' => [['match' => ['name' => ['query' => $searchText, 'boost' => 10]]]],
                    'filter' => [['terms' => ['type' => $expectedTypes]]],
                ]
            ))
            ->willReturn(['hits' => ['hits' => []]]);

        ($this->controller)($this->request($searchText));
    }

    public function provideSearchTexts(): array
    {
        return [
            'street being typed' => ['lentedreef', 'match_bool_prefix', ['street', 'municipality', 'submunicipality', 'place']],
            'house number at the end' => ['lentedreef 2', 'match', ['street', 'submunicipality', 'address', 'place']],
            'house number with a letter' => ['kerkstraat 12a', 'match', ['street', 'submunicipality', 'address', 'place']],
            'city after the house number' => ['kerkstraat 12 gen', 'match_bool_prefix', ['street', 'submunicipality', 'address', 'place']],
            'postal code' => ['3010', 'match_bool_prefix', ['submunicipality']],
            'postal code being typed' => ['30', 'match_bool_prefix', ['submunicipality']],
        ];
    }

    /**
     * @test
     */
    public function it_gives_a_municipality_its_region_as_search_filter(): void
    {
        $this->client->method('search')->willReturn(['hits' => ['hits' => [
            ['_source' => [
                'type' => 'municipality',
                'label' => 'Leuven',
                'regions' => ['nis-24062'],
                'location' => ['lat' => 50.87959, 'lon' => 4.70093],
            ]],
        ]]]);

        $response = ($this->controller)($this->request('leuven'));

        $this->assertSame(
            ['member' => [
                [
                    'type' => 'municipality',
                    'label' => 'Leuven',
                    'searchFilter' => ['regions' => ['nis-24062']],
                ],
            ]],
            Json::decodeAssociatively((string) $response->getBody())
        );
    }

    /**
     * @test
     */
    public function it_shows_a_sub_municipality_as_a_municipality_with_its_region_as_search_filter(): void
    {
        $this->client->method('search')->willReturn(['hits' => ['hits' => [
            ['_source' => [
                'type' => 'submunicipality',
                'label' => 'Kessel-Lo (3010)',
                'regions' => ['nis-24062C'],
                'location' => ['lat' => 50.88943, 'lon' => 4.72002],
            ]],
        ]]]);

        $response = ($this->controller)($this->request('3010'));

        $this->assertSame(
            ['member' => [
                [
                    'type' => 'municipality',
                    'label' => 'Kessel-Lo (3010)',
                    'searchFilter' => ['regions' => ['nis-24062C']],
                ],
            ]],
            Json::decodeAssociatively((string) $response->getBody())
        );
    }

    /**
     * @test
     */
    public function it_refuses_more_than_one_search_text(): void
    {
        $this->expectException(UnsupportedParameterValue::class);

        ($this->controller)(new ApiRequest(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/location-suggestions')
                ->withQueryParams(['q' => ['lentedreef', 'kerkstraat']])
        ));
    }

    /**
     * @test
     */
    public function it_returns_as_many_suggestions_as_the_limit_asks_for(): void
    {
        $this->client->expects($this->once())
            ->method('search')
            ->with($this->callback(fn (array $params): bool => $params['body']['size'] === 25))
            ->willReturn(['hits' => ['hits' => []]]);

        ($this->controller)($this->request('lentedreef', ['limit' => '25']));
    }

    /**
     * @test
     * @dataProvider provideLimitsOutsideTheRange
     * @param string|list<string> $limit
     */
    public function it_refuses_a_limit_that_is_not_a_number_from_1_to_50(string|array $limit): void
    {
        $this->client->expects($this->never())->method('search');

        $this->expectException(UnsupportedParameterValue::class);
        $this->expectExceptionMessage('The "limit" parameter must be a number from 1 to 50.');

        ($this->controller)($this->request('lentedreef', ['limit' => $limit]));
    }

    public function provideLimitsOutsideTheRange(): array
    {
        return [
            'zero' => ['0'],
            'negative' => ['-1'],
            'above the maximum' => ['51'],
            'not a number' => ['abc'],
            'empty' => [''],
            'more than one' => [['5', '10']],
        ];
    }

    /**
     * @test
     * @dataProvider provideSearchFilters
     * @param list<string> $expectedTypes
     */
    public function it_only_suggests_the_types_with_the_asked_search_filter(
        string $searchText,
        string $searchFilter,
        array $expectedTypes
    ): void {
        $this->client->expects($this->once())
            ->method('search')
            ->with($this->callback(
                fn (array $params): bool => $params['body']['query']['function_score']['query']['bool']['filter'] === [
                    ['terms' => ['type' => $expectedTypes]],
                ]
            ))
            ->willReturn(['hits' => ['hits' => []]]);

        ($this->controller)($this->request($searchText, ['searchFilter' => $searchFilter]));
    }

    public function provideSearchFilters(): array
    {
        return [
            'points without a number' => ['lentedreef', 'coordinates', ['street', 'place']],
            'points with a number' => ['lentedreef 2', 'coordinates', ['street', 'address', 'place']],
            'areas without a number' => ['leuven', 'regions', ['municipality', 'submunicipality']],
            'areas with a number' => ['kessel-lo 3010', 'regions', ['submunicipality']],
            'areas for a postal code' => ['3010', 'regions', ['submunicipality']],
        ];
    }

    /**
     * @test
     */
    public function it_suggests_nothing_when_a_postal_code_is_typed_and_only_points_are_asked(): void
    {
        $this->client->expects($this->never())->method('search');

        $response = ($this->controller)($this->request('3010', ['searchFilter' => 'coordinates']));

        $this->assertSame(['member' => []], Json::decodeAssociatively((string) $response->getBody()));
    }

    /**
     * @test
     * @dataProvider provideUnknownSearchFilters
     * @param string|list<string> $searchFilter
     */
    public function it_refuses_a_search_filter_other_than_coordinates_or_regions(string|array $searchFilter): void
    {
        $this->client->expects($this->never())->method('search');

        $this->expectException(UnsupportedParameterValue::class);
        $this->expectExceptionMessage('The "searchFilter" parameter must be "coordinates" or "regions".');

        ($this->controller)($this->request('lentedreef', ['searchFilter' => $searchFilter]));
    }

    public function provideUnknownSearchFilters(): array
    {
        return [
            'a type' => ['street'],
            'empty' => [''],
            'both' => [['coordinates', 'regions']],
        ];
    }

    /**
     * @test
     */
    public function it_puts_the_suggestions_near_the_user_first(): void
    {
        $this->client->expects($this->once())
            ->method('search')
            ->with($this->callback(
                fn (array $params): bool => $params['body']['query']['function_score']['functions'] === [
                    [
                        'gauss' => ['location' => ['origin' => ['lat' => 50.8896, 'lon' => 4.7202], 'scale' => '10km']],
                        'weight' => 2,
                    ],
                    ['weight' => 1],
                ]
                    && $params['body']['query']['function_score']['score_mode'] === 'sum'
                    && $params['body']['query']['function_score']['boost_mode'] === 'multiply'
                    && isset($params['body']['query']['function_score']['query']['function_score']['field_value_factor'])
            ))
            ->willReturn(['hits' => ['hits' => []]]);

        ($this->controller)($this->request('lentedreef', ['coordinates' => '50.8896,4.7202']));
    }

    /**
     * @test
     * @dataProvider provideInvalidCoordinates
     * @param string|list<string> $coordinates
     */
    public function it_refuses_coordinates_that_are_not_a_single_lat_lon_value(string|array $coordinates): void
    {
        $this->client->expects($this->never())->method('search');

        $this->expectException(UnsupportedParameterValue::class);

        ($this->controller)($this->request('lentedreef', ['coordinates' => $coordinates]));
    }

    public function provideInvalidCoordinates(): array
    {
        return [
            'one number' => ['50.8896'],
            'latitude out of range' => ['91,4.7202'],
            'more than one' => [['50.8896,4.7202', '51.0543,3.7174']],
        ];
    }

    /**
     * @param array<string, string|list<string>> $otherParameters
     */
    private function request(string $searchText, array $otherParameters = []): ApiRequest
    {
        return new ApiRequest(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/location-suggestions')
                ->withQueryParams(['q' => $searchText] + $otherParameters)
        );
    }
}
