<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\SearchService\Event;

use CultuurNet\UDB3\Search\ElasticSearch\ElasticSearchDocumentRepository;
use CultuurNet\UDB3\Search\ElasticSearch\JsonDocument\EventTransformer;
use CultuurNet\UDB3\Search\ElasticSearch\JsonDocument\Properties\GroupedByPlaceTransformer;
use CultuurNet\UDB3\Search\ElasticSearch\PathEndIdUrlParser;
use CultuurNet\UDB3\Search\ElasticSearch\Region\GeoShapeQueryRegionService;
use CultuurNet\UDB3\Search\Event\EventSearchProjector;
use CultuurNet\UDB3\Search\JsonDocument\JsonDocumentFetcher;
use CultuurNet\UDB3\Search\JsonDocument\JsonDocumentTransformer;
use CultuurNet\UDB3\Search\JsonDocument\JsonTransformerPsrLogger;
use CultuurNet\UDB3\Search\JsonDocument\TransformingJsonDocumentIndexService;
use CultuurNet\UDB3\SearchService\BaseServiceProvider;
use CultuurNet\UDB3\Search\ElasticSearch\Client\ElasticSearchClient;

final class EventIndexationServiceProvider extends BaseServiceProvider
{
    public function provides(string $id): bool
    {
        return in_array($id, [
            'event_search_projector',
            'event_bus_subscribers',
        ], true);
    }

    public function register(): void
    {
        $this->add(
            'event_search_projector',
            function (): EventSearchProjector {
                $transformer = new JsonDocumentTransformer(
                    new EventTransformer(
                        new JsonTransformerPsrLogger(
                            $this->get('logger.amqp.udb3')
                        ),
                        new PathEndIdUrlParser(),
                        $this->get(GeoShapeQueryRegionService::class),
                        new GroupedByPlaceTransformer(
                            $this->get(ElasticSearchClient::class),
                            $this->parameter('elasticsearch.place.read_index'),
                            $this->parameter('elasticsearch.place.write_index'),
                            new PathEndIdUrlParser()
                        )
                    )
                );

                $repository = new ElasticSearchDocumentRepository(
                    $this->get(ElasticSearchClient::class),
                    $this->parameter('elasticsearch.event.write_index'),
                    $this->parameter('elasticsearch.event.document_type'),
                    $this->get('elasticsearch_indexation_strategy')
                );

                $service = new TransformingJsonDocumentIndexService(
                    $this->get(JsonDocumentFetcher::class)->withIncludeMetadata()->withEmbedContributors(),
                    $transformer,
                    $repository
                );
                $service->setLogger($this->get('logger.amqp.udb3'));

                return new EventSearchProjector($service);
            },
            'event_bus_subscribers'
        );
    }
}
