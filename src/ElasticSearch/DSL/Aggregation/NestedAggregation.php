<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\ElasticSearch\DSL\Aggregation;

use CultuurNet\UDB3\Search\ElasticSearch\DSL\BuilderInterface;

final class NestedAggregation implements BuilderInterface
{
    /**
     * @param array<string, BuilderInterface> $aggregations
     */
    public function __construct(
        private readonly string $path,
        private readonly array $aggregations
    ) {
    }

    public function toArray(): array
    {
        return [
            'nested' => ['path' => $this->path],
            'aggregations' => array_map(
                static fn (BuilderInterface $subAggregation): array => $subAggregation->toArray(),
                $this->aggregations
            ),
        ];
    }
}
