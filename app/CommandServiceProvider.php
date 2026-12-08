<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\SearchService;

use Broadway\EventHandling\EventBus;
use CultuurNet\UDB3\Search\ElasticSearch\Operations\SchemaVersions;
use CultuurNet\UDB3\SearchService\Console\CheckIndexExistsCommand;
use CultuurNet\UDB3\SearchService\Console\ConsumeCommand;
use CultuurNet\UDB3\SearchService\Console\CreateAutocompleteAnalyzerCommand;
use CultuurNet\UDB3\SearchService\Console\CreateIndexCommand;
use CultuurNet\UDB3\SearchService\Console\CreateLowerCaseExactMatchAnalyzerCommand;
use CultuurNet\UDB3\SearchService\Console\CreateLowerCaseStandardAnalyzerCommand;
use CultuurNet\UDB3\SearchService\Console\DeleteIndexCommand;
use CultuurNet\UDB3\SearchService\Console\GetAliasesCommand;
use CultuurNet\UDB3\SearchService\Console\IndexOpenAddressCommand;
use CultuurNet\UDB3\SearchService\Console\IndexPlacesCommand;
use CultuurNet\UDB3\SearchService\Console\IndexRegionsCommand;
use CultuurNet\UDB3\SearchService\Console\InstallGeoShapesCommand;
use CultuurNet\UDB3\SearchService\Console\InstallUDB3CoreCommand;
use CultuurNet\UDB3\SearchService\Console\MigrateElasticSearchCommand;
use CultuurNet\UDB3\SearchService\Console\ReindexPermanentOffersCommand;
use CultuurNet\UDB3\SearchService\Console\ReindexUDB3CoreCommand;
use CultuurNet\UDB3\SearchService\Console\UpdateIndexAliasCommand;
use CultuurNet\UDB3\SearchService\Console\UpdateUdb3CoreMappingCommand;
use CultuurNet\UDB3\SearchService\Console\UpdateRegionMappingCommand;
use CultuurNet\UDB3\SearchService\Error\LoggerFactory;
use CultuurNet\UDB3\SearchService\Error\LoggerName;
use CultuurNet\UDB3\Search\ElasticSearch\Client\ElasticSearchClient;
use CultuurNet\UDB3\Search\LocationSuggestions\MunicipalityRegions;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\CommandLoader\ContainerCommandLoader;
use Symfony\Component\Finder\Finder;

final class CommandServiceProvider extends BaseServiceProvider
{
    public function provides(string $id): bool
    {
        return in_array($id, [
            Application::class,
        ], true);
    }

    public function register(): void
    {
        $this->add(
            Application::class,
            function (): Application {
                $commandMap = [
                    'elasticsearch:migrate' => MigrateElasticSearchCommand::class,
                    'elasticsearch:aliases' => GetAliasesCommand::class,
                    'lowercase-exact-match-analyzer:create' => CreateLowerCaseExactMatchAnalyzerCommand::class,
                    'lowercase-standard-analyzer:create' => CreateLowerCaseStandardAnalyzerCommand::class,
                    'autocomplete-analyzer:create' => CreateAutocompleteAnalyzerCommand::class,
                    'index:exists' => CheckIndexExistsCommand::class,
                    'index:create' => CreateIndexCommand::class,
                    'index:delete' => DeleteIndexCommand::class,
                    'index:update-alias' => UpdateIndexAliasCommand::class,
                    'udb3-core:core-mapping' => UpdateUdb3CoreMappingCommand::class,
                    'udb3-core:reindex' => ReindexUDB3CoreCommand::class,
                    'udb3-core:reindex-permanent' => ReindexPermanentOffersCommand::class,
                    'udb3-core:install' => InstallUDB3CoreCommand::class,
                    'geoshapes:region-mapping' => UpdateRegionMappingCommand::class,
                    'geoshapes:index-regions' => IndexRegionsCommand::class,
                    'geoshapes:install' => InstallGeoShapesCommand::class,
                    'location-suggestions:index-openaddress' => IndexOpenAddressCommand::class,
                    'location-suggestions:index-places' => IndexPlacesCommand::class,
                ];

                foreach (AmqpProvider::getConsumers($this) as $consumerKey => $consumerConfig) {
                    $commandName = $this->getAmqpConsumerCommandName($consumerKey);
                    $commandMap[$commandName] = $commandName;
                }

                $application = new Application('udb3-search');

                $application->setCommandLoader(
                    new ContainerCommandLoader(
                        $this->getContainer(),
                        $commandMap
                    )
                );

                return $application;
            }
        );

        $this->add(
            GetAliasesCommand::class,
            fn (): GetAliasesCommand => new GetAliasesCommand(
                $this->get(ElasticSearchClient::class),
                LoggerFactory::create($this->getContainer(), LoggerName::forCli())
            )
        );

        $this->add(
            CreateIndexCommand::class,
            fn (): CreateIndexCommand => new CreateIndexCommand(
                $this->get(ElasticSearchClient::class),
                $this->parameter('elasticsearch.number_of_shards'),
                $this->parameter('elasticsearch.number_of_replicas')
            )
        );

        $this->add(
            UpdateUdb3CoreMappingCommand::class,
            fn (): UpdateUdb3CoreMappingCommand => new UpdateUdb3CoreMappingCommand(
                $this->get(ElasticSearchClient::class),
                $this->parameter('elasticsearch.udb3_core_index.prefix') . SchemaVersions::udb3Core()
            )
        );

        $this->add(
            ReindexUDB3CoreCommand::class,
            function (): ReindexUDB3CoreCommand {
                $command = new ReindexUDB3CoreCommand(
                    $this->get(ElasticSearchClient::class),
                    $this->parameter('elasticsearch.udb3_core_index.reindexation.from'),
                    $this->get(EventBus::class),
                    $this->get('elasticsearch_indexation_strategy'),
                    $this->parameter('elasticsearch.udb3_core_index.reindexation.scroll_ttl'),
                    $this->parameter('elasticsearch.udb3_core_index.reindexation.scroll_size'),
                    $this->parameter('elasticsearch.udb3_core_index.reindexation.bulk_threshold')
                );
                return $command;
            }
        );

        $this->add(
            ReindexPermanentOffersCommand::class,
            function (): ReindexPermanentOffersCommand {
                $command = new ReindexPermanentOffersCommand(
                    $this->get(ElasticSearchClient::class),
                    $this->parameter('elasticsearch.udb3_core_index.reindexation.from'),
                    $this->get(EventBus::class),
                    $this->get('elasticsearch_indexation_strategy'),
                    $this->parameter('elasticsearch.udb3_core_index.reindexation.scroll_ttl'),
                    $this->parameter('elasticsearch.udb3_core_index.reindexation.scroll_size'),
                    $this->parameter('elasticsearch.udb3_core_index.reindexation.bulk_threshold')
                );
                return $command;
            }
        );

        $this->add(
            InstallUDB3CoreCommand::class,
            function (): InstallUDB3CoreCommand {
                $command = new InstallUDB3CoreCommand(
                    $this->get(ElasticSearchClient::class),
                    $this->parameter('elasticsearch.udb3_core_index.prefix') . SchemaVersions::udb3Core(),
                    $this->parameter('elasticsearch.udb3_core_index.write_alias'),
                    $this->parameter('elasticsearch.udb3_core_index.read_alias')
                );
                return $command;
            }
        );

        $this->add(
            UpdateRegionMappingCommand::class,
            function (): UpdateRegionMappingCommand {
                $command = new UpdateRegionMappingCommand(
                    $this->get(ElasticSearchClient::class),
                    $this->parameter('elasticsearch.geoshapes_index.prefix') . SchemaVersions::geoshapes()
                );
                return $command;
            }
        );

        $this->add(
            IndexRegionsCommand::class,
            function (): IndexRegionsCommand {
                $command = new IndexRegionsCommand(
                    $this->get(ElasticSearchClient::class),
                    $this->get(Finder::class),
                    $this->parameter('elasticsearch.geoshapes_index.indexation.to'),
                    __DIR__ . '/../' . $this->parameter('elasticsearch.geoshapes_index.indexation.path'),
                    $this->parameter('elasticsearch.geoshapes_index.indexation.fileName')
                );
                return $command;
            }
        );

        $this->add(
            InstallGeoShapesCommand::class,
            fn (): InstallGeoShapesCommand => new InstallGeoShapesCommand(
                $this->get(ElasticSearchClient::class),
                $this->parameter('elasticsearch.geoshapes_index.prefix') . SchemaVersions::geoshapes(),
                $this->parameter('elasticsearch.geoshapes_index.write_alias'),
                $this->parameter('elasticsearch.geoshapes_index.read_alias')
            )
        );

        $this->add(
            IndexOpenAddressCommand::class,
            fn (): IndexOpenAddressCommand => new IndexOpenAddressCommand(
                $this->get(ElasticSearchClient::class),
                SchemaVersions::locationSuggestions(),
                $this->parameter('elasticsearch.location_suggestions_index.read_alias'),
                $this->parameter('elasticsearch.number_of_shards'),
                $this->parameter('elasticsearch.number_of_replicas'),
                new MunicipalityRegions($this->parameter('facet_mapping_regions')),
                $this->parameter('elasticsearch.location_suggestions_index.openaddress_files') ?? []
            )
        );

        $this->add(
            IndexPlacesCommand::class,
            fn (): IndexPlacesCommand => new IndexPlacesCommand(
                $this->get(ElasticSearchClient::class),
                SchemaVersions::locationSuggestions(),
                $this->parameter('elasticsearch.location_suggestions_index.read_alias'),
                $this->parameter('elasticsearch.place.read_index'),
                $this->parameter('elasticsearch.number_of_shards'),
                $this->parameter('elasticsearch.number_of_replicas'),
                new MunicipalityRegions($this->parameter('facet_mapping_regions'))
            )
        );

        foreach (AmqpProvider::getConsumers($this) as $consumerKey => $consumerConfig) {
            $name = $this->getAmqpConsumerCommandName($consumerKey);
            $serviceName = 'amqp.' . $consumerKey;
            $queueName = $consumerConfig['queue'] ?? 'unknown';
            $this->add(
                $name,
                fn () => (new ConsumeCommand($name, $this->get($serviceName)))
                    ->setDescription('Process messages from ' . $queueName . ' queue')
            );
        }
    }

    private function getAmqpConsumerCommandName(string $consumerKey): string
    {
        return 'consume-' . $consumerKey;
    }
}
