<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\Console;

use CultuurNet\UDB3\Search\ElasticSearch\Client\ElasticSearchClient;
use CultuurNet\UDB3\Search\ElasticSearch\Client\ElasticSearchIndices;
use CultuurNet\UDB3\Search\LocationSuggestions\LocationSuggestionsIndices;
use CultuurNet\UDB3\Search\LocationSuggestions\MunicipalityRegions;
use CultuurNet\UDB3\SearchService\Console\IndexPlacesCommand;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class IndexPlacesCommandTest extends TestCase
{
    private const CURRENT_PLACES_INDEX = 'location_suggestions_places_vcurrent_20261208120000';
    private const RECREATED_PLACES_INDEX = 'location_suggestions_places_vcurrent_20261209120000';
    private const OLDER_PLACES_INDEX = 'location_suggestions_places_volder_20261201120000';
    private const CURRENT_ADDRESSES_INDEX = 'location_suggestions_addresses_vcurrent_20261208120000';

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

        $command = new IndexPlacesCommand($client, 'current', 'read_alias', 'udb3_core_read', null, null, new MunicipalityRegions([]));
        $command->setApplication(new Application());
        $this->commandTester = new CommandTester($command);
    }

    /**
     * @test
     */
    public function it_skips_when_both_aliases_point_to_the_same_places_index_with_the_current_mapping(): void
    {
        $this->givenTheAliasesPointTo([self::CURRENT_ADDRESSES_INDEX, self::CURRENT_PLACES_INDEX], [self::CURRENT_PLACES_INDEX]);

        $this->indices->expects($this->never())->method('exists');

        $exitCode = $this->commandTester->execute(['--skip-if-schema-unchanged' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
    }

    /**
     * @test
     */
    public function it_fills_when_the_read_alias_has_a_places_index_with_an_older_mapping(): void
    {
        $this->givenTheAliasesPointTo([self::CURRENT_ADDRESSES_INDEX, self::OLDER_PLACES_INDEX], [self::OLDER_PLACES_INDEX]);

        $this->expectFillToStart();

        $this->commandTester->execute(['--skip-if-schema-unchanged' => true]);
    }

    /**
     * @test
     */
    public function it_fills_when_the_read_alias_has_no_places_index_yet(): void
    {
        $this->givenTheAliasesPointTo([self::CURRENT_ADDRESSES_INDEX], []);

        $this->expectFillToStart();

        $this->commandTester->execute(['--skip-if-schema-unchanged' => true]);
    }

    /**
     * @test
     */
    public function it_fills_when_only_the_write_alias_has_a_places_index_with_the_current_mapping(): void
    {
        $this->givenTheAliasesPointTo([self::CURRENT_ADDRESSES_INDEX, self::OLDER_PLACES_INDEX], [self::CURRENT_PLACES_INDEX]);

        $this->expectFillToStart();

        $this->commandTester->execute(['--skip-if-schema-unchanged' => true]);
    }

    /**
     * @test
     */
    public function it_fills_when_a_recreate_with_the_current_mapping_was_killed_halfway(): void
    {
        $this->givenTheAliasesPointTo([self::CURRENT_ADDRESSES_INDEX, self::CURRENT_PLACES_INDEX], [self::RECREATED_PLACES_INDEX]);

        $this->expectFillToStart();

        $this->commandTester->execute(['--skip-if-schema-unchanged' => true]);
    }

    /**
     * @test
     */
    public function it_fills_without_the_option_even_when_the_mapping_is_unchanged(): void
    {
        $this->givenTheAliasesPointTo([self::CURRENT_ADDRESSES_INDEX, self::CURRENT_PLACES_INDEX], [self::CURRENT_PLACES_INDEX]);

        $this->expectFillToStart();

        $this->commandTester->execute([]);
    }

    /**
     * @test
     */
    public function it_refuses_recreate_and_skip_together(): void
    {
        $this->indices->expects($this->never())->method('exists');

        $exitCode = $this->commandTester->execute(['--recreate' => true, '--skip-if-schema-unchanged' => true]);

        $this->assertSame(Command::FAILURE, $exitCode);
    }

    /**
     * @param string[] $readAliasIndexNames
     * @param string[] $writeAliasIndexNames
     */
    private function givenTheAliasesPointTo(array $readAliasIndexNames, array $writeAliasIndexNames): void
    {
        $this->indices->method('get')->willReturnMap([
            [['index' => 'read_alias'], array_fill_keys($readAliasIndexNames, [])],
            [['index' => LocationSuggestionsIndices::PLACES_WRITE_ALIAS], array_fill_keys($writeAliasIndexNames, [])],
        ]);
    }

    private function expectFillToStart(): void
    {
        // Stopping at the first step of the fill keeps the scroll and bulk requests out of this test.
        $this->indices->expects($this->once())
            ->method('exists')
            ->willThrowException(new RuntimeException('Fill started.'));
        $this->expectExceptionMessage('Fill started.');
    }
}
