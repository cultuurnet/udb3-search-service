<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\ElasticSearch\DSL\Aggregation;

use PHPUnit\Framework\TestCase;

final class NestedAggregationTest extends TestCase
{
    /**
     * @test
     */
    public function it_produces_a_nested_aggregation_with_sub_aggregations(): void
    {
        $aggregation = new NestedAggregation(
            path: 'groupedByPlace',
            aggregations: ['places' => new TermsAggregation(field: 'groupedByPlace.id')]
        );

        $this->assertSame(
            [
                'nested' => ['path' => 'groupedByPlace'],
                'aggregations' => [
                    'places' => ['terms' => ['field' => 'groupedByPlace.id']],
                ],
            ],
            $aggregation->toArray()
        );
    }
}
