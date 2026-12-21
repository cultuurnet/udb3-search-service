<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\ElasticSearch\Offer;

use CultuurNet\UDB3\Search\Country;
use CultuurNet\UDB3\Search\ElasticSearch\PredefinedQueryFieldsInterface;
use CultuurNet\UDB3\Search\Geocoding\Coordinate\Coordinates;
use CultuurNet\UDB3\Search\Address\PostalCode;
use CultuurNet\UDB3\Search\Creator;
use CultuurNet\UDB3\Search\ElasticSearch\AbstractElasticSearchQueryBuilder;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Aggregation\CardinalityAggregation;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Aggregation\FilterAggregation;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Aggregation\NestedAggregation;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Aggregation\TermsAggregation;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Aggregation\TopHitsAggregation;
use CultuurNet\UDB3\Search\ElasticSearch\ElasticSearchDistance;
use CultuurNet\UDB3\Search\ElasticSearch\KnownLanguages;
use CultuurNet\UDB3\Search\GeoBoundsParameters;
use CultuurNet\UDB3\Search\GeoDistanceParameters;
use CultuurNet\UDB3\Search\Label\LabelName;
use CultuurNet\UDB3\Search\Language\Language;
use CultuurNet\UDB3\Search\Offer\Age;
use CultuurNet\UDB3\Search\Offer\AttendanceMode;
use CultuurNet\UDB3\Search\Offer\AudienceType;
use CultuurNet\UDB3\Search\Offer\CalendarType;
use CultuurNet\UDB3\Search\Offer\Cdbid;
use CultuurNet\UDB3\Search\Offer\DayOfWeek;
use CultuurNet\UDB3\Search\Offer\FacetName;
use CultuurNet\UDB3\Search\Offer\OfferQueryBuilderInterface;
use CultuurNet\UDB3\Search\Offer\Status;
use CultuurNet\UDB3\Search\Offer\SubEventQueryParameters;
use CultuurNet\UDB3\Search\Offer\TermId;
use CultuurNet\UDB3\Search\Offer\TermLabel;
use CultuurNet\UDB3\Search\Offer\LocalTime;
use CultuurNet\UDB3\Search\Offer\WorkflowStatus;
use CultuurNet\UDB3\Search\PriceInfo\Price;
use CultuurNet\UDB3\Search\Region\RegionId;
use CultuurNet\UDB3\Search\SortBuilders;
use CultuurNet\UDB3\Search\SortOrder;
use DateTimeImmutable;
use LogicException;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\BuilderInterface;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Query\Compound\BoolClause;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Query\Compound\BoolQuery;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Query\FullText\MatchQuery;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Query\Geo\GeoBoundingBoxQuery;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Query\Geo\GeoDistanceQuery;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Query\Geo\GeoShapeQuery;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Query\Joining\NestedQuery;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Query\MatchAllQuery;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Query\TermLevel\RangeQuery;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Query\TermLevel\TermQuery;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Sort\GeoDistanceSort;
use CultuurNet\UDB3\Search\ElasticSearch\DSL\Sort\NestedFieldSort;

final class ElasticSearchOfferQueryBuilder extends AbstractElasticSearchQueryBuilder implements
    OfferQueryBuilderInterface
{
    public const EVENTS_GROUPED_BY_PLACE = 'eventsGroupedByPlace';

    // Online events are linked to this nil place, which has no address.
    private const NIL_LOCATION_ID = '00000000-0000-0000-0000-000000000000';

    private PredefinedQueryFieldsInterface $predefinedQueryStringFields;

    /**
     * Size to be used for term aggregations.
     *
     * @see https://www.elastic.co/guide/en/elasticsearch/reference/current/search-aggregations-bucket-terms-aggregation.html#search-aggregations-bucket-terms-aggregation-size
     */
    private ?int $aggregationSize;

    /**
     * Set by withGroupByPlace(). The aggregation itself is added in build(), because it needs the geo filters that
     * come after it.
     */
    private ?int $numberOfGroupedPlaces = null;

    /**
     * The geo filters on the places in groupedByPlace, used when grouping by place. They have to match the same place,
     * so build() adds them together as one nested query.
     *
     * @var BuilderInterface[]
     */
    private array $groupedPlaceGeoFilters = [];

    private bool $hasLocationGeoFilter = false;

    public function __construct(int $aggregationSize = null)
    {
        parent::__construct();

        $this->predefinedQueryStringFields = new OfferPredefinedQueryStringFields();
        $this->aggregationSize = $aggregationSize;

        $this->extraQueryParameters['_source'] = ['@id', '@type', 'originalEncodedJsonLd', 'regions', 'typicalAgeRange', 'birthdateRange'];
    }

    /**
     * @return string[]
     */
    protected function getPredefinedQueryStringFields(Language ...$languages): array
    {
        return $this->predefinedQueryStringFields->getPredefinedFields(...$languages);
    }

    public function withCdbIdFilter(Cdbid $cdbid): self
    {
        return $this->withMatchQuery('id', $cdbid->toString());
    }

    public function withLocationCdbIdFilter(Cdbid $locationCdbid): self
    {
        return $this->withMatchQuery('location.id', $locationCdbid->toString());
    }

    public function withDeparturePlaceCdbIdFilter(Cdbid ...$departurePlaceCdbIds): self
    {
        $c = $this;
        foreach ($departurePlaceCdbIds as $id) {
            $c = $c->withMatchQuery('departurePlaces', $id->toString());
        }
        return $c;
    }

    public function withOrganizerCdbIdFilter(Cdbid $organizerCdbId): self
    {
        return $this->withMatchQuery('organizer.id', $organizerCdbId->toString());
    }

    public function withMainLanguageFilter(Language $mainLanguage): self
    {
        return $this->withMatchQuery('mainLanguage', $mainLanguage->getCode());
    }

    public function withLanguageFilter(Language $language): self
    {
        return $this->withMatchQuery('languages', $language->getCode());
    }

    public function withCompletedLanguageFilter(Language $language): self
    {
        return $this->withMatchQuery('completedLanguages', $language->getCode());
    }

    public function withAvailableRangeFilter(
        DateTimeImmutable $from = null,
        DateTimeImmutable $to = null
    ): self {
        $this->guardDateRange('available', $from, $to);
        return $this->withDateRangeQuery('availableRange', $from, $to);
    }

    public function withBirthdateRangeFilter(?DateTimeImmutable $from, ?DateTimeImmutable $to): self
    {
        $rangeQuery = $this->createRangeQuery(
            'birthdateRange',
            $from === null ? null : $from->format('Y-m-d'),
            $to === null ? null : $to->format('Y-m-d')
        );

        if ($rangeQuery === null) {
            return $this;
        }

        $c = $this->getClone();
        $c->boolQuery->add($rangeQuery, BoolClause::Filter);
        return $c;
    }

    public function withWorkflowStatusFilter(WorkflowStatus ...$workflowStatuses): self
    {
        return $this->withMultiValueMatchQuery(
            'workflowStatus',
            array_map(
                static fn (WorkflowStatus $workflowStatus): string => $workflowStatus->toString(),
                $workflowStatuses
            )
        );
    }

    public function withCreatedRangeFilter(
        DateTimeImmutable $from = null,
        DateTimeImmutable $to = null
    ): self {
        $this->guardDateRange('created', $from, $to);
        return $this->withDateRangeQuery('created', $from, $to);
    }

    public function withModifiedRangeFilter(
        DateTimeImmutable $from = null,
        DateTimeImmutable $to = null
    ): self {
        $this->guardDateRange('modified', $from, $to);
        return $this->withDateRangeQuery('modified', $from, $to);
    }

    public function withCreatorFilter(Creator $creator): self
    {
        return $this->withMatchQuery('creator', $creator->toString());
    }

    public function withDateRangeFilter(
        DateTimeImmutable $from = null,
        DateTimeImmutable $to = null
    ): self {
        $this->guardDateRange('date', $from, $to);
        return $this->withDateRangeQuery('dateRange', $from, $to);
    }

    public function withLocalTimeRangeFilter(?int $localTimeFrom, ?int $localTimeTo): self
    {
        $this->guardNaturalIntegerRange(
            'localTime',
            $localTimeFrom === null ? null : new LocalTime($localTimeFrom),
            $localTimeTo === null ? null : new LocalTime($localTimeTo)
        );
        return $this->withRangeQuery('localTimeRange', $localTimeFrom, $localTimeTo);
    }

    public function withStatusFilter(Status ...$statuses): self
    {
        return $this->withMultiValueMatchQuery(
            'status',
            array_map(
                static fn (Status $status): string => $status->value,
                $statuses
            )
        );
    }

    public function withAttendanceModeFilter(AttendanceMode ...$attendanceModes): self
    {
        return $this->withMultiValueMatchQuery(
            'attendanceMode',
            array_map(
                static fn (AttendanceMode $attendanceMode): string => $attendanceMode->value,
                $attendanceModes
            )
        );
    }

    public function withRecurringOnDayOfWeekFilter(DayOfWeek ...$dayOfWeeks): self
    {
        return $this->withMultiValueMatchQuery(
            'recurringOnDayOfWeek',
            array_map(
                static fn (DayOfWeek $dayOfWeek): string => $dayOfWeek->value,
                $dayOfWeeks
            )
        );
    }

    /**
     * The hours are indexed per day of week, so the requested day of week is the field to range
     * over rather than a separate filter. No recurringOnDayOfWeek term query is added on top: a hit
     * on the day key already proves the offer recurs on that day.
     */
    public function withRecurringOnLocalTimeRangeFilter(
        ?int $recurringOnLocalTimeFrom,
        ?int $recurringOnLocalTimeTo,
        DayOfWeek ...$dayOfWeeks
    ): self {
        if ($recurringOnLocalTimeFrom === null && $recurringOnLocalTimeTo === null) {
            return $this->withRecurringOnDayOfWeekFilter(...$dayOfWeeks);
        }

        $this->guardNaturalIntegerRange(
            'recurringOnLocalTime',
            $recurringOnLocalTimeFrom === null ? null : new LocalTime($recurringOnLocalTimeFrom),
            $recurringOnLocalTimeTo === null ? null : new LocalTime($recurringOnLocalTimeTo)
        );

        return $this->withAnyOfQueries(
            ...array_filter(
                array_map(
                    fn (DayOfWeek $dayOfWeek): ?RangeQuery => $this->createHalfOpenRangeQuery(
                        'recurringOnLocalTimeRange.' . $dayOfWeek->value,
                        $recurringOnLocalTimeFrom,
                        $recurringOnLocalTimeTo
                    ),
                    $dayOfWeeks
                )
            )
        );
    }

    public function withBookingAvailabilityFilter(string $bookingAvailability): self
    {
        return $this->withMatchQuery('bookingAvailability', $bookingAvailability);
    }

    public function withSubEventFilter(SubEventQueryParameters $subEventQueryParameters): self
    {
        $from = $subEventQueryParameters->getDateFrom();
        $to = $subEventQueryParameters->getDateTo();
        $localTimeFrom = $subEventQueryParameters->getLocalTimeFrom();
        $localTimeTo = $subEventQueryParameters->getLocalTimeTo();
        $statuses = $subEventQueryParameters->getStatuses();
        $bookingAvailability = $subEventQueryParameters->getBookingAvailability();
        $hasChildcare = $subEventQueryParameters->getHasChildcare();
        $hasOvernightStay = $subEventQueryParameters->getHasOvernightStay();

        $this->guardDateRange('date', $from, $to);

        if ($localTimeFrom && $localTimeTo) {
            $this->guardNaturalIntegerRange('localTime', new LocalTime($localTimeFrom), new LocalTime($localTimeTo));
        }

        $queries = [];

        if ($from || $to) {
            $queries[] = $this->createRangeQuery(
                'subEvent.dateRange',
                $from?->format(DATE_ATOM),
                $to?->format(DATE_ATOM)
            );
        }

        if ($localTimeFrom || $localTimeTo) {
            $queries[] = $this->createRangeQuery(
                'subEvent.localTimeRange',
                $subEventQueryParameters->getLocalTimeFrom(),
                $subEventQueryParameters->getLocalTimeTo()
            );
        }

        if (count($statuses) > 0) {
            $queries[] = $this->createMultiValueMatchQuery(
                'subEvent.status',
                array_map(
                    static fn (Status $status): string => $status->value,
                    $statuses
                )
            );
        }

        if ($bookingAvailability !== null) {
            $queries[] = new MatchQuery('subEvent.bookingAvailability', $bookingAvailability);
        }

        if ($hasChildcare !== null) {
            $queries[] = new TermQuery('subEvent.hasChildcare', $hasChildcare);
        }

        if ($hasOvernightStay !== null) {
            $queries[] = new TermQuery('subEvent.hasOvernightStay', $hasOvernightStay);
        }

        return $this->withBooleanFilterQueryOnNestedObject(
            'subEvent',
            ...$queries
        );
    }

    public function withCalendarTypeFilter(CalendarType ...$calendarTypes): self
    {
        return $this->withMultiValueMatchQuery(
            'calendarType',
            array_map(
                static fn (CalendarType $calendarType): string => $calendarType->toString(),
                $calendarTypes
            )
        );
    }

    public function withPostalCodeFilter(PostalCode $postalCode): self
    {
        return $this->withMultiFieldMatchQuery(
            (new KnownLanguages())->fieldNames(
                'address.{{lang}}.postalCode'
            ),
            $postalCode->toString()
        );
    }

    public function withAddressCountryFilter(Country $country): self
    {
        return $this->withMultiFieldMatchQuery(
            (new KnownLanguages())->fieldNames(
                'address.{{lang}}.addressCountry'
            ),
            $country->toString()
        );
    }

    public function withRegionFilter(
        string $regionIndexName,
        RegionId $regionId
    ): self {
        return $this->withGeoFilter(
            fn (string $field): GeoShapeQuery => new GeoShapeQuery(
                field: $field,
                id: $regionId->toString(),
                index: $regionIndexName,
                path: 'location'
            ),
            'geo'
        );
    }

    public function withGeoDistanceFilter(GeoDistanceParameters $geoDistanceParameters): self
    {
        return $this->withGeoFilter(
            fn (string $field): GeoDistanceQuery => new GeoDistanceQuery(
                $field,
                ElasticSearchDistance::fromDistance($geoDistanceParameters->getMaximumDistance()),
                $geoDistanceParameters->getCoordinates()
            ),
            'geo_point'
        );
    }

    public function withGeoBoundsFilter(GeoBoundsParameters $geoBoundsParameters): self
    {
        return $this->withGeoFilter(
            fn (string $field): GeoBoundingBoxQuery => new GeoBoundingBoxQuery(
                $field,
                $geoBoundsParameters->getNorthWestCoordinates(),
                $geoBoundsParameters->getSouthEastCoordinates()
            ),
            'geo_point'
        );
    }

    /**
     * When grouping by place, the geo filter goes on the places in groupedByPlace, so an event matches when its
     * location or one of its departure places lies in the area. Otherwise it goes on the location of the event.
     *
     * @param callable(string): BuilderInterface $createQuery Creates the query for the given geo field
     */
    private function withGeoFilter(callable $createQuery, string $locationField): self
    {
        $c = $this->getClone();

        if ($c->numberOfGroupedPlaces !== null) {
            $c->groupedPlaceGeoFilters[] = $createQuery('groupedByPlace.geo_point');
            return $c;
        }

        $c->hasLocationGeoFilter = true;
        $c->boolQuery->add($createQuery($locationField), BoolClause::Filter);
        return $c;
    }

    public function withAudienceTypeFilter(AudienceType $audienceType): self
    {
        return $this->withMatchQuery('audienceType', $audienceType->toString());
    }

    public function withChildrenOnlyFilter(bool $childrenOnly): self
    {
        return $this->withTermQuery('childrenOnly', $childrenOnly);
    }

    public function withAgeRangeFilter(Age $minimum = null, Age $maximum = null): self
    {
        $this->guardNaturalIntegerRange('age', $minimum, $maximum);

        $minimum = is_null($minimum) ? null : $minimum->toNative();
        $maximum = is_null($maximum) ? null : $maximum->toNative();

        return $this->withRangeQuery('typicalAgeRange', $minimum, $maximum);
    }

    public function withAllAgesFilter(bool $include): self
    {
        return $this->withTermQuery('allAges', $include);
    }

    public function withPriceRangeFilter(Price $minimum = null, Price $maximum = null): self
    {
        $this->guardNaturalIntegerRange('price', $minimum, $maximum);

        $minimum = is_null($minimum) ? null : $minimum->toFloat();
        $maximum = is_null($maximum) ? null : $maximum->toFloat();

        return $this->withRangeQuery('price', $minimum, $maximum);
    }

    public function withMediaObjectsFilter(bool $include): self
    {
        $min = $include ? 1 : null;
        $max = $include ? null : 0;

        return $this->withRangeQuery('mediaObjectsCount', $min, $max);
    }

    public function withVideosFilter(bool $include): self
    {
        $min = $include ? 1 : null;
        $max = $include ? null : 0;

        return $this->withRangeQuery('videosCount', $min, $max);
    }

    public function withUiTPASFilter(bool $include): self
    {
        $uitpasQuery = 'labels:(UiTPAS* OR Paspartoe)';

        if (!$include) {
            $uitpasQuery = "!({$uitpasQuery})";
        }

        return $this->withQueryStringQuery(queryString: $uitpasQuery, type: BoolClause::Filter);
    }

    public function withHasOvernightStayFilter(bool $hasOvernightStay): self
    {
        return $this->withTermQuery('hasOvernightStay', $hasOvernightStay);
    }

    public function withHasChildcareFilter(bool $hasChildcare): self
    {
        return $this->withTermQuery('hasChildcare', $hasChildcare);
    }

    public function withTermIdFilter(TermId $termId): self
    {
        return $this->withMatchQuery('terms.id', $termId->toString());
    }

    public function withTermLabelFilter(TermLabel $termLabel): self
    {
        return $this->withMatchQuery('terms.label', $termLabel->toString());
    }

    public function withLocationTermIdFilter(TermId $locationTermId): self
    {
        return $this->withMatchQuery('location.terms.id', $locationTermId->toString());
    }

    public function withLocationTermLabelFilter(TermLabel $locationTermLabel): self
    {
        return $this->withMatchQuery('location.terms.label', $locationTermLabel->toString());
    }

    public function withLabelFilter(LabelName $label): self
    {
        return $this->withMatchQuery('labels', $label->toString());
    }

    public function withLocationLabelFilter(LabelName $locationLabel): self
    {
        return $this->withMatchQuery('location.labels', $locationLabel->toString());
    }

    public function withOrganizerLabelFilter(LabelName $organizerLabel): self
    {
        return $this->withMatchQuery('organizer.labels', $organizerLabel->toString());
    }

    public function withDuplicateFilter(bool $isDuplicate): self
    {
        return $this->withTermQuery('isDuplicate', $isDuplicate);
    }

    public function withProductionIdFilter(string $productionId): self
    {
        return $this->withMatchQuery('production.id', $productionId);
    }

    public function withRecommendationForFilter(string $eventId): self
    {
        return $this->withBooleanFilterQueryOnNestedObject(
            'metadata.recommendationFor',
            new TermQuery('metadata.recommendationFor.event', $eventId)
        );
    }

    public function withContributorsFilter(string $email): OfferQueryBuilderInterface
    {
        return $this->withMatchQuery('contributors', $email);
    }

    public function withFacet(FacetName $facetName): self
    {
        $facetField = match ($facetName) {
            FacetName::Regions => 'regions.keyword',
            FacetName::Types => 'typeIds',
            FacetName::Themes => 'themeIds',
            FacetName::Facilities => 'facilityIds',
            FacetName::Labels => 'labels.keyword',
        };

        $c = $this->getClone();
        $c->search->addAggregation(
            name: $facetName->value,
            aggregation: new TermsAggregation(field: $facetField, size: $this->aggregationSize)
        );
        return $c;
    }

    public function withSortByScore(SortOrder $sortOrder): self
    {
        return $this->withFieldSort('_score', $sortOrder);
    }

    public function withSortByCompleteness(SortOrder $sortOrder): self
    {
        return $this->withFieldSort('completeness', $sortOrder);
    }

    public function withSortByAvailableTo(SortOrder $sortOrder): self
    {
        return $this->withFieldSort('availableTo', $sortOrder);
    }

    public function withSortByCreated(SortOrder $sortOrder): self
    {
        return $this->withFieldSort('created', $sortOrder);
    }

    public function withSortByModified(SortOrder $sortOrder): self
    {
        return $this->withFieldSort('modified', $sortOrder);
    }

    /**
     * @see https://www.elastic.co/guide/en/elasticsearch/guide/current/sorting-by-distance.html
     */
    public function withSortByDistance(Coordinates $coordinates, SortOrder $sortOrder): self
    {
        return $this->withSort(
            new GeoDistanceSort(
                field: 'geo_point',
                location: $coordinates,
                order: $sortOrder
            )
        );
    }

    public function withSortByPopularity(SortOrder $sortOrder): self
    {
        return $this->withFieldSort('metadata.popularity', $sortOrder);
    }

    public function withSortByRecommendationScore(string $recommendationFor, SortOrder $sortOrder): self
    {
        return $this->withSort(
            new NestedFieldSort(
                field: 'metadata.recommendationFor.score',
                order: $sortOrder,
                path: 'metadata.recommendationFor',
                filter: new TermQuery('metadata.recommendationFor.event', $recommendationFor)
            )
        );
    }

    public function withGroupByPlace(int $numberOfPlaces): self
    {
        if ($this->hasLocationGeoFilter) {
            throw new LogicException(
                'Call withGroupByPlace() before the geo filters, so they also match on the departure places.'
            );
        }

        $c = $this->getClone();
        $c->numberOfGroupedPlaces = $numberOfPlaces;

        // The response only lists places, so fetching the matching events would be wasted work.
        $c->search->setSize(0);

        return $c;
    }

    public function build(): array
    {
        if ($this->numberOfGroupedPlaces === null) {
            return parent::build();
        }

        $c = $this->getClone();
        $placeFilter = $c->createFilter($c->groupedPlaceGeoFilters);

        // All geo filters in one nested query, so an event only matches when one of its places lies in every area.
        if ($c->groupedPlaceGeoFilters !== []) {
            $c->boolQuery->add(new NestedQuery('groupedByPlace', $placeFilter), BoolClause::Filter);
        }

        // groupedByPlace holds the location and the departure places of each event, see GroupedByPlaceTransformer.
        // Only places with coordinates are in it, because a place without them can't be shown on the map.
        $c->search->addAggregation(
            name: self::EVENTS_GROUPED_BY_PLACE,
            aggregation: new NestedAggregation(
                path: 'groupedByPlace',
                aggregations: [
                    // The same geo filters again, so only the places in the area are counted and returned.
                    'matchingPlaces' => new FilterAggregation(
                        filter: $placeFilter,
                        aggregations: [
                            // An event has one entry per place, with all its roles, so the number of entries in a
                            // bucket is the number of events on that place. The places are sorted on that number.
                            'places' => new TermsAggregation(
                                field: 'groupedByPlace.id',
                                size: $this->numberOfGroupedPlaces,
                                exclude: [self::NIL_LOCATION_ID],
                                aggregations: [
                                    'place' => new TopHitsAggregation(
                                        size: 1,
                                        source: [
                                            'groupedByPlace.@id',
                                            'groupedByPlace.name',
                                            'groupedByPlace.geo_point',
                                        ]
                                    ),
                                    'locations' => new FilterAggregation(
                                        new TermQuery('groupedByPlace.roles', 'location')
                                    ),
                                    'departures' => new FilterAggregation(
                                        new TermQuery('groupedByPlace.roles', 'departure')
                                    ),
                                ]
                            ),
                            'totalPlaces' => new CardinalityAggregation(field: 'groupedByPlace.id'),
                        ]
                    ),
                ]
            )
        );

        return $c->buildWithoutGrouping();
    }

    private function buildWithoutGrouping(): array
    {
        return parent::build();
    }

    /**
     * @param BuilderInterface[] $filters
     */
    private function createFilter(array $filters): BuilderInterface
    {
        if ($filters === []) {
            return new MatchAllQuery();
        }

        if (count($filters) === 1) {
            return $filters[0];
        }

        $boolQuery = new BoolQuery();
        foreach ($filters as $filter) {
            $boolQuery->add($filter, BoolClause::Filter);
        }
        return $boolQuery;
    }

    public function withGroupByProductionId(): self
    {
        $c = clone $this;
        $c->extraQueryParameters['collapse']['field'] = 'productionCollapseValue';

        // Add a "total" aggregation based on the number of results with a distinct value for productionCollapseValue
        // to calculate the correct number of total results. (The normal total number of hits is unaffected by a
        // collapse. See https://www.elastic.co/guide/en/elasticsearch/reference/6.8/search-request-collapse.html)
        $c->search->addAggregation(
            name: 'total',
            aggregation: new CardinalityAggregation(field: 'productionCollapseValue')
        );

        return $c;
    }

    public function withSortBuilders(array $sorts, array $sortBuilders): OfferQueryBuilderInterface
    {
        /** @var OfferQueryBuilderInterface $builder */
        $builder = (new SortBuilders($this))->build($sorts, $sortBuilders);
        return $builder;
    }
}
