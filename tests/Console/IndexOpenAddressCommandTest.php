<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\Console;

use CultuurNet\UDB3\Search\ElasticSearch\Client\ElasticSearchClient;
use CultuurNet\UDB3\Search\ElasticSearch\Client\ElasticSearchIndices;
use CultuurNet\UDB3\Search\LocationSuggestions\MunicipalityRegions;
use CultuurNet\UDB3\SearchService\Console\IndexOpenAddressCommand;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class IndexOpenAddressCommandTest extends TestCase
{
    private const CURRENT_INDEX = 'location_suggestions_addresses_vcurrent_20261208120000';
    private const OLDER_INDEX = 'location_suggestions_addresses_volder_20261201120000';

    /**
     * @var ElasticSearchIndices&MockObject
     */
    private $indices;

    private CommandTester $commandTester;

    protected function setUp(): void
    {
        $this->indices = $this->createMock(ElasticSearchIndices::class);
        $client = $this->createMock(ElasticSearchClient::class);
        $client->method('indices')->willReturn($this->indices);

        $command = new IndexOpenAddressCommand($client, 'current', 'alias', null, null, new MunicipalityRegions([]), []);
        $command->setApplication(new Application());
        $this->commandTester = new CommandTester($command);
    }

    /**
     * @test
     */
    public function it_skips_the_import_when_the_alias_has_an_addresses_index_with_the_current_mapping(): void
    {
        $this->givenTheAliasPointsTo(self::CURRENT_INDEX);

        $this->indices->expects($this->never())->method('create');

        $exitCode = $this->commandTester->execute(['files' => ['openaddress.csv'], '--skip-if-schema-unchanged' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
    }

    /**
     * @test
     */
    public function it_imports_when_the_alias_has_an_addresses_index_with_an_older_mapping(): void
    {
        $this->givenTheAliasPointsTo(self::OLDER_INDEX);

        $this->expectImportToStart();

        $this->commandTester->execute(['files' => ['openaddress.csv'], '--skip-if-schema-unchanged' => true]);
    }

    /**
     * @test
     */
    public function it_imports_without_the_option_even_when_the_mapping_is_unchanged(): void
    {
        $this->givenTheAliasPointsTo(self::CURRENT_INDEX);

        $this->expectImportToStart();

        $this->commandTester->execute(['files' => ['openaddress.csv']]);
    }

    /**
     * @test
     */
    public function it_fails_without_files_even_when_the_mapping_is_unchanged(): void
    {
        $this->givenTheAliasPointsTo(self::CURRENT_INDEX);

        $this->indices->expects($this->never())->method('create');

        $exitCode = $this->commandTester->execute(['--skip-if-schema-unchanged' => true]);

        $this->assertSame(Command::FAILURE, $exitCode);
    }

    private function givenTheAliasPointsTo(string $indexName): void
    {
        $this->indices->method('get')->with(['index' => 'alias'])->willReturn([$indexName => []]);
    }

    private function expectImportToStart(): void
    {
        // Stopping at the first step of the import keeps the CSV reading and bulk requests out of this test.
        $this->indices->expects($this->once())
            ->method('create')
            ->willThrowException(new RuntimeException('Import started.'));
        $this->expectExceptionMessage('Import started.');
    }
}
