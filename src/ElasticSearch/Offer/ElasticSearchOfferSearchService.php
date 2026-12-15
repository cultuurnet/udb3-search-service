<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\ElasticSearch\Offer;

use CultuurNet\UDB3\Search\ElasticSearch\AbstractElasticSearchQueryBuilder;
use CultuurNet\UDB3\Search\ElasticSearch\ElasticSearchPagedResultSetFactoryInterface;
use CultuurNet\UDB3\Search\ElasticSearch\HasElasticSearchClient;
use CultuurNet\UDB3\Search\Offer\OfferQueryBuilderInterface;
use CultuurNet\UDB3\Search\Offer\OfferSearchServiceInterface;
use CultuurNet\UDB3\Search\Offer\PlaceEventCount;
use CultuurNet\UDB3\Search\Offer\EventsGroupedByPlace;
use CultuurNet\UDB3\Search\PagedResultSet;
use CultuurNet\UDB3\Search\ElasticSearch\Client\ElasticSearchClient;

final class ElasticSearchOfferSearchService implements OfferSearchServiceInterface
{
    use HasElasticSearchClient;

    private ElasticSearchPagedResultSetFactoryInterface $pagedResultSetFactory;

    public function __construct(
        ElasticSearchClient $elasticSearchClient,
        string $indexName,
        string $documentType,
        ElasticSearchPagedResultSetFactoryInterface $pagedResultSetFactory
    ) {
        $this->elasticSearchClient = $elasticSearchClient;
        $this->indexName = $indexName;
        $this->documentType = $documentType;
        $this->pagedResultSetFactory = $pagedResultSetFactory;
    }

    public function search(OfferQueryBuilderInterface $queryBuilder): PagedResultSet
    {
        $parameters = [];
        if ($queryBuilder instanceof AbstractElasticSearchQueryBuilder) {
            $parameters = $queryBuilder->createUrlParameters();
        }

        $response = $this->executeQuery($queryBuilder->build(), $parameters);

        return $this->pagedResultSetFactory->createPagedResultSet(
            $queryBuilder->getLimit()->toInteger(),
            $response
        );
    }

    public function groupEventsByPlace(OfferQueryBuilderInterface $queryBuilder): EventsGroupedByPlace
    {
        $parameters = [];
        if ($queryBuilder instanceof AbstractElasticSearchQueryBuilder) {
            $parameters = $queryBuilder->createUrlParameters();
        }

        $response = $this->executeQuery($queryBuilder->build(), $parameters);

        $aggregation = $response['aggregations'][ElasticSearchOfferQueryBuilder::EVENTS_GROUPED_BY_PLACE]['matchingPlaces']
            ?? [];
        $buckets = $aggregation['places']['buckets'] ?? [];

        $places = array_map(
            static function (array $bucket): PlaceEventCount {
                $place = $bucket['place']['hits']['hits'][0]['_source'];
                $departureEventCount = (int) $bucket['departures']['doc_count'];

                return new PlaceEventCount(
                    $place['@id'],
                    $place['name'] ?? [],
                    (float) $place['geo_point']['lat'],
                    (float) $place['geo_point']['lon'],
                    (int) $bucket['doc_count'] - $departureEventCount,
                    $departureEventCount
                );
            },
            $buckets
        );

        return new EventsGroupedByPlace((int) ($aggregation['totalPlaces']['value'] ?? 0), ...$places);
    }
}
