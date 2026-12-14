<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\SearchService\Console;

use CultuurNet\UDB3\Search\ElasticSearch\Client\ElasticSearchClient;
use CultuurNet\UDB3\Search\ElasticSearch\Operations\GetIndexNamesFromAlias;
use CultuurNet\UDB3\Search\ElasticSearch\Operations\ReplaceLocationSuggestionsIndex;
use CultuurNet\UDB3\Search\LocationSuggestions\LocationSuggestionsIndices;
use CultuurNet\UDB3\Search\LocationSuggestions\MunicipalityRegions;
use CultuurNet\UDB3\Search\LocationSuggestions\OpenAddressCsvReader;
use CultuurNet\UDB3\Search\LocationSuggestions\OpenAddressDocuments;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class IndexOpenAddressCommand extends AbstractElasticSearchCommand
{
    public function __construct(
        ElasticSearchClient $client,
        private readonly string $schemaVersion,
        private readonly string $alias,
        private readonly ?int $numberOfShards,
        private readonly ?int $numberOfReplicas,
        private readonly MunicipalityRegions $municipalityRegions,
        /** @var list<string> */
        private readonly array $configuredFiles
    ) {
        parent::__construct($client);
    }

    protected function configure(): void
    {
        $this
            ->setName('location-suggestions:index-openaddress')
            ->setDescription('Indexes the BeST OpenAddress CSV files into a new location suggestions address index and replaces the previous address index in the alias with it.')
            ->addArgument(
                'files',
                InputArgument::IS_ARRAY,
                'The OpenAddress CSV files, for example openaddress-bevlg.csv openaddress-bewal.csv openaddress-bebru.csv. Without files, the command reads the files listed in elasticsearch.location_suggestions_index.openaddress_files. If both are undefined, nothing happens.'
            )
            ->addOption(
                'skip-if-schema-unchanged',
                null,
                InputOption::VALUE_NONE,
                'Does nothing when the alias already points to an address index with the current mapping.'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $logger = $this->getLogger($output);

        /** @var list<string> $files */
        $files = $input->getArgument('files') ?: $this->configuredFiles;

        // Checked before the skip, so a deploy also fails on a missing file list and not only once the mapping changes.
        if ($files === []) {
            $logger->error('Pass the OpenAddress CSV files as arguments, or list them in elasticsearch.location_suggestions_index.openaddress_files.');
            return self::FAILURE;
        }

        if ($input->getOption('skip-if-schema-unchanged')) {
            $liveIndexNames = (new GetIndexNamesFromAlias($this->getElasticSearchClient(), $logger))->run($this->alias);
            if (LocationSuggestionsIndices::containsAddressesIndexForSchema($liveIndexNames, $this->schemaVersion)) {
                $logger->info("{$this->alias} already has an address index with the current mapping, so nothing to do.");
                return self::SUCCESS;
            }
        }

        $logger->info('Indexing ' . implode(', ', $files) . '.');

        // The date keeps a re-index with an unchanged mapping apart from the live index.
        $indexName = LocationSuggestionsIndices::addressesPrefixForSchema($this->schemaVersion) . date('YmdHis');

        $operation = new ReplaceLocationSuggestionsIndex($this->getElasticSearchClient(), $logger);
        $operation->run(
            $indexName,
            LocationSuggestionsIndices::ADDRESSES_PREFIX . '*',
            $this->alias,
            new OpenAddressDocuments(new OpenAddressCsvReader($files), $this->municipalityRegions, $logger),
            $this->numberOfShards,
            $this->numberOfReplicas
        );

        // The rows are streamed, so memory should stay flat however large the CSVs get.
        // Logging the peak shows when a change starts loading everything at once.
        $logger->info(sprintf('Peak memory: %d MB.', memory_get_peak_usage(true) / 1024 / 1024));

        return self::SUCCESS;
    }
}
