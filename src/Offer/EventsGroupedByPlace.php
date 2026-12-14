<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\Offer;

final class EventsGroupedByPlace
{
    /**
     * @var PlaceEventCount[]
     */
    public readonly array $places;

    public function __construct(
        public readonly int $totalPlaces,
        PlaceEventCount ...$places
    ) {
        $this->places = $places;
    }
}
