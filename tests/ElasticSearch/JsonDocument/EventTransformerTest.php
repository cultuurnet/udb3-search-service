<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\ElasticSearch\JsonDocument;

use CultuurNet\UDB3\Search\FileReader;
use DateTimeInterface;
use Cake\Chronos\Chronos;
use CultuurNet\UDB3\Search\ElasticSearch\PathEndIdUrlParser;
use CultuurNet\UDB3\Search\ElasticSearch\Region\RegionServiceInterface;
use CultuurNet\UDB3\Search\ElasticSearch\Client\ElasticSearchClient;
use CultuurNet\UDB3\Search\ElasticSearch\JsonDocument\Properties\GroupedByPlaceTransformer;
use CultuurNet\UDB3\Search\ElasticSearch\SimpleArrayLogger;
use CultuurNet\UDB3\Search\Json;
use CultuurNet\UDB3\Search\JsonDocument\JsonTransformerPsrLogger;
use CultuurNet\UDB3\Search\Region\RegionId;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class EventTransformerTest extends TestCase
{
    /**
     * @var RegionServiceInterface&MockObject
     */
    private $regionService;

    private SimpleArrayLogger $simpleArrayLogger;

    private EventTransformer $transformer;

    protected function setUp(): void
    {
        Chronos::setTestNow(Chronos::createFromFormat(DateTimeInterface::ATOM, '2017-05-09T15:11:32+02:00'));

        $this->regionService = $this->createMock(RegionServiceInterface::class);

        $this->simpleArrayLogger = new SimpleArrayLogger();

        $this->transformer = new EventTransformer(
            new JsonTransformerPsrLogger(
                $this->simpleArrayLogger
            ),
            new PathEndIdUrlParser(),
            $this->regionService,
            new GroupedByPlaceTransformer(
                $this->createMock(ElasticSearchClient::class),
                'udb3_core_read',
                'udb3_core_write',
                new PathEndIdUrlParser()
            ),
            9900
        );
    }

    protected function tearDown(): void
    {
        Chronos::setTestNow();
    }

    /**
     * @test
     */
    public function it_transforms_required_fields(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original.json',
            __DIR__ . '/data/event/indexed.json'
        );
    }

    /**
     * @test
     */
    public function it_transforms_events_with_duplicated_locations(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-duplicated-location.json',
            __DIR__ . '/data/event/indexed-with-multiple-location-ids.json'
        );
    }

    /**
     * @test
     */
    public function it_transforms_the_birthdate_range_into_a_gte_lte_range_and_derives_the_age_range(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-birthdate-range.json',
            __DIR__ . '/data/event/indexed-with-birthdate-range.json'
        );
    }

    /**
     * @test
     */
    public function it_derives_the_birthdate_range_from_the_typical_age_range(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-typical-age-range.json',
            __DIR__ . '/data/event/indexed-with-typical-age-range.json'
        );
    }

    /**
     * @test
     */
    public function it_logs_missing_required_fields(): void
    {
        $original = [];

        $expected = [
            '@type' => 'Event',
            'isDuplicate' => false,
            'originalEncodedJsonLd' => '{}',
            'audienceType' => 'everyone',
            'childrenOnly' => false,
            'hasOvernightStay' => null,
            'hasChildcare' => false,
            'mediaObjectsCount' => 0,
            'videosCount' => 0,
            'metadata' => [
                'popularity' => 0,
            ],
            'status' => 'Available',
            'attendanceMode' => 'offline',
            'bookingAvailability' => 'Available',
            'indexedAt' => '2017-05-09T15:11:32+02:00',
            'recurringOnDayOfWeek' => [],
            'recurringOnLocalTimeRange' => (object) [],
        ];

        $expectedLogs = [
            ['warning', "Missing expected field '@id'.", []],
            ['warning', "Missing expected field 'mainLanguage'.", []],
            ['warning', "Missing expected field 'languages'.", []],
            ['warning', "Missing expected field 'completedLanguages'.", []],
            ['warning', "Missing expected field 'name'.", []],
            ['warning', "Missing expected field 'calendarType'.", []],
            ['warning', "Missing expected field 'creator'.", []],
            ['warning', "Missing expected field 'created'.", []],
            ['warning', "Missing expected field 'workflowStatus'.", []],
            ['warning', "Missing expected field 'location'.", []],
        ];

        $actual = $this->transformer->transform($original, []);
        $this->assertEquals($expected, $actual);
        $this->assertEquals($expectedLogs, $this->simpleArrayLogger->getLogs());
    }

    /**
     * @test
     */
    public function it_correctly_transforms_local_time_range_in_events_with_end_date_the_day_after_start_date(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-end-date-the-day-after-start-date.json',
            __DIR__ . '/data/event/indexed-with-end-date-the-day-after-start-date.json'
        );
    }

    /**
     * @test
     */
    public function it_transforms_events_with_multiple_dates(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-multiple-dates.json',
            __DIR__ . '/data/event/indexed-with-multiple-dates.json',
            [
                ['warning', 'Missing expected field \'creator\'.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_indexes_has_overnight_stay_true_when_a_sub_event_is_true(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-overnight-true.json',
            __DIR__ . '/data/event/indexed-overnight-true.json',
            [
                ['warning', 'Missing expected field \'creator\'.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_indexes_has_overnight_stay_false_when_every_sub_event_is_false(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-overnight-false.json',
            __DIR__ . '/data/event/indexed-overnight-false.json',
            [
                ['warning', 'Missing expected field \'creator\'.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_indexes_has_overnight_stay_null_when_every_sub_event_is_absent(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-overnight-absent.json',
            __DIR__ . '/data/event/indexed-overnight-absent.json',
            [
                ['warning', 'Missing expected field \'creator\'.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_transforms_permanent_events_to_an_infinite_date_range(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-permanent.json',
            __DIR__ . '/data/event/indexed-permanent.json',
            [
                ['warning', 'Missing expected field \'creator\'.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_transforms_periodic_events(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-periodic.json',
            __DIR__ . '/data/event/indexed-periodic.json',
            [
                ['warning', 'Missing expected field \'creator\'.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_transforms_periodic_opening_hours_to_date_ranges(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-periodic-with-opening-hours.json',
            __DIR__ . '/data/event/indexed-periodic-with-opening-hours.json'
        );
    }

    /**
     * @test
     */
    public function it_transforms_permanent_opening_hours_to_date_ranges(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-permanent-with-opening-hours.json',
            __DIR__ . '/data/event/indexed-permanent-with-opening-hours.json'
        );
    }

    /**
     * @test
     */
    public function it_skips_closed_days_for_periodic_events(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-periodic-with-closed-days.json',
            __DIR__ . '/data/event/indexed-periodic-with-closed-days.json'
        );
    }

    /**
     * @test
     */
    public function it_skips_closed_days_for_permanent_events(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-permanent-with-closed-days.json',
            __DIR__ . '/data/event/indexed-permanent-with-closed-days.json'
        );
    }

    /**
     * @test
     */
    public function it_skips_multi_day_closed_ranges_for_periodic_events(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-periodic-with-multi-day-closed-range.json',
            __DIR__ . '/data/event/indexed-periodic-with-multi-day-closed-range.json'
        );
    }

    /**
     * @test
     */
    public function it_skips_multi_day_closed_ranges_for_permanent_events(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-permanent-with-multi-day-closed-range.json',
            __DIR__ . '/data/event/indexed-permanent-with-multi-day-closed-range.json'
        );
    }

    /**
     * @test
     */
    public function it_skips_multiple_closed_ranges_for_periodic_events(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-periodic-with-multiple-closed-ranges.json',
            __DIR__ . '/data/event/indexed-periodic-with-multiple-closed-ranges.json'
        );
    }

    /**
     * @test
     */
    public function it_skips_multiple_closed_ranges_for_permanent_events(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-permanent-with-multiple-closed-ranges.json',
            __DIR__ . '/data/event/indexed-permanent-with-multiple-closed-ranges.json'
        );
    }

    /**
     * @test
     */
    public function it_uses_adjusted_opening_hours_for_adjusted_days(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-periodic-with-adjusted-day.json',
            __DIR__ . '/data/event/indexed-periodic-with-adjusted-day.json'
        );
    }

    /**
     * @test
     */
    public function it_generates_sub_events_for_exceptionally_open_adjusted_days(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-periodic-with-adjusted-day-exceptional-opening.json',
            __DIR__ . '/data/event/indexed-periodic-with-adjusted-day-exceptional-opening.json'
        );
    }

    /**
     * @test
     */
    public function it_uses_adjusted_opening_hours_for_multi_day_adjusted_ranges(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-periodic-with-adjusted-multi-day-range.json',
            __DIR__ . '/data/event/indexed-periodic-with-adjusted-multi-day-range.json'
        );
    }

    /**
     * @test
     */
    public function it_skips_adjusted_days_when_overridden_by_a_closed_day(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-periodic-adjusted-day-overridden-by-closed-day.json',
            __DIR__ . '/data/event/indexed-periodic-adjusted-day-overridden-by-closed-day.json'
        );
    }

    /**
     * @test
     */
    public function it_uses_adjusted_opening_hours_for_multiple_adjusted_ranges(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-periodic-with-multiple-adjusted-ranges.json',
            __DIR__ . '/data/event/indexed-periodic-with-multiple-adjusted-ranges.json'
        );
    }

    /**
     * @test
     */
    public function it_uses_adjusted_opening_hours_for_permanent_events(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-permanent-with-adjusted-day.json',
            __DIR__ . '/data/event/indexed-permanent-with-adjusted-day.json'
        );
    }

    /**
     * @test
     */
    public function it_logs_incorrect_opening_hours_and_does_not_transform_them(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-periodic-with-wrong-opening-hours.json',
            __DIR__ . '/data/event/indexed-periodic-without-date-range.json',
            [
                ['warning', "Missing expected field 'openingHours[0].dayOfWeek'.", []],
                ['warning', "Missing expected field 'openingHours[1].closes'.", []],
                ['warning', "Missing expected field 'openingHours[2].opens'.", []],
                ['warning', "Unknown day 'st. patrick's day' in opening hours.", []],
                ['warning', "Missing expected field 'subEvent'.", []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_does_not_polyfill_sub_event_for_unknown_calendar_types(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-wrong-calendar-type.json',
            __DIR__ . '/data/event/indexed-with-wrong-calendar-type.json',
            [
                ['warning', "Could not polyfill subEvent for unknown calendarType 'foobar'.", []],
                ['warning', "Missing expected field 'subEvent'.", []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_logs_missing_start_date_when_sub_event_is_also_missing(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-without-start-date.json',
            __DIR__ . '/data/event/indexed-without-start-date.json',
            [
                ['warning', "Missing expected field 'startDate'.", []],
                ['warning', "Missing expected field 'subEvent'.", []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_logs_missing_end_date_when_sub_event_is_also_missing(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-without-end-date.json',
            __DIR__ . '/data/event/indexed-without-end-date.json',
            [
                ['warning', "Missing expected field 'endDate'.", []],
                ['warning', "Missing expected field 'subEvent'.", []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_logs_missing_start_and_end_date_in_sub_events(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-multiple-dates-and-wrong-sub-events.json',
            __DIR__ . '/data/event/indexed-with-multiple-dates-without-date-range.json',
            [
                ['warning', "Missing expected field 'subEvent[0].startDate'.", []],
                ['warning', "Missing expected field 'subEvent[1].endDate'.", []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_skips_sub_events_with_start_date_after_end_date(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-multiple-dates-and-invalid-subevent-date-range.json',
            __DIR__ . '/data/event/indexed-with-multiple-dates-and-invalid-subevent-date-range.json',
            [
                ['warning', 'subEvent[1] skipped: start date is after end date.', []],
                ['warning', "Missing expected field 'creator'.", []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_skips_sub_events_with_start_date_after_end_date_for_single_events(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-single-with-invalid-date-range.json',
            __DIR__ . '/data/event/indexed-single-with-invalid-date-range.json',
            [
                ['warning', 'subEvent[0] skipped: start date is after end date.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_skips_sub_events_with_start_date_after_end_date_for_periodic_events(): void
    {
        // Opening hours spanning midnight (opens 20:00, closes 02:00) produce an inverted sub-event
        // since both times are applied to the same calendar day. Only the invalid Tuesday occurrence
        // should be dropped; the valid Monday occurrence must still be indexed.
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-periodic-with-midnight-crossing-opening-hours.json',
            __DIR__ . '/data/event/indexed-periodic-with-midnight-crossing-opening-hours.json',
            [
                ['warning', 'subEvent[1] skipped: start date is after end date.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_skips_sub_events_with_start_date_after_end_date_for_permanent_events(): void
    {
        // Same midnight-crossing scenario as periodic events, but for a permanent event with a normal weekly
        // opening hours schedule spanning its full rolling date window. The Saturday evening slot (22:00-02:00)
        // is invalid on every occurrence, so it logs one warning per week while every other valid sub-event
        // (weekdays, Saturday/Sunday daytime) is still indexed.
        $original = Json::decodeAssociatively(
            FileReader::read(__DIR__ . '/data/event/original-permanent-with-midnight-crossing-opening-hours.json')
        );
        $expected = Json::decode(
            FileReader::read(__DIR__ . '/data/event/indexed-permanent-with-midnight-crossing-opening-hours.json')
        );
        $actual = Json::decode(Json::encode($this->transformer->transform($original, [])));

        $this->assertEquals($expected, $actual);

        $logs = $this->simpleArrayLogger->getLogs();
        $this->assertCount(78, $logs);
        $this->assertEquals(
            ['warning', 'subEvent[7] skipped: start date is after end date.', []],
            $logs[0]
        );
    }

    /**
     * @test
     */
    public function it_skips_sub_events_with_start_date_after_end_date_for_permanent_events_with_adjusted_opening_hours(): void
    {
        // Adjusted opening hours go through the same code path as regular opening hours when generating
        // sub-events, so a midnight-crossing adjusted day must be dropped the same way.
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-permanent-with-midnight-crossing-adjusted-opening-hours.json',
            __DIR__ . '/data/event/indexed-permanent-with-midnight-crossing-adjusted-opening-hours.json',
            [
                ['warning', 'subEvent[0] skipped: start date is after end date.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_keeps_sub_events_where_start_date_equals_end_date(): void
    {
        // Equal timestamps (<=) must not be treated as inverted; all three sub-events here
        // share the same start/end and must appear in the indexed output unchanged.
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-multiple-dates.json',
            __DIR__ . '/data/event/indexed-with-multiple-dates.json',
            [
                ['warning', "Missing expected field 'creator'.", []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_transforms_optional_fields_if_present(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-optional-fields.json',
            __DIR__ . '/data/event/indexed-with-optional-fields.json',
            [
                ['warning', 'Missing expected field \'calendarType\'.', []],
                ['warning', 'Found availableFrom but workflowStatus is DRAFT.', []],
                ['warning', 'Missing expected field \'creator\'.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_transforms_unavailable_date_ranges_from_sub_events(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-unavailable-dates.json',
            __DIR__ . '/data/event/indexed-with-unavailable-dates.json'
        );
    }

    /**
     * @test
     */
    public function it_transforms_unavailable_status(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-unavailable-status.json',
            __DIR__ . '/data/event/indexed-with-unavailable-status.json'
        );
    }

    /**
     * @test
     */
    public function it_transforms_attendance_mode(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-attendance-mode-mixed.json',
            __DIR__ . '/data/event/indexed-with-attendance-mode-mixed.json'
        );
    }

    /**
     * @test
     */
    public function it_transforms_unavailable_booking_availability(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-unavailable-booking-availability.json',
            __DIR__ . '/data/event/indexed-with-unavailable-booking-availability.json'
        );
    }

    /**
     * @test
     */
    public function it_transforms_typical_age_range_for_everyone_to_all_ages_true(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-for-all-ages.json',
            __DIR__ . '/data/event/indexed-for-all-ages.json'
        );
    }

    /**
     * @test
     */
    public function it_skips_wrong_typical_age_range(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-wrong-typical-age-range.json',
            __DIR__ . '/data/event/indexed-without-typical-age-range.json'
        );
    }

    /**
     * @test
     */
    public function it_skips_wrong_available_from(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-wrong-available-from.json',
            __DIR__ . '/data/event/indexed-without-available-from.json',
            [
                ['warning', 'Found availableFrom but workflowStatus is DRAFT.', []],
                ['error', 'Could not parse availableFrom as an ISO-8601 datetime.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_uses_endDate_if_availableTo_is_malformed(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-wrong-available-to.json',
            __DIR__ . '/data/event/indexed-with-end-date-as-available-to.json',
            [
                ['warning', 'Found availableFrom but workflowStatus is DRAFT.', []],
                ['error', 'Could not parse availableTo as an ISO-8601 datetime.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_uses_endDate_if_availableTo_is_missing(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-available-to-missing.json',
            __DIR__ . '/data/event/indexed-with-end-date-as-available-to-which-was-missing.json',
            [
                ['warning', 'Found availableFrom but workflowStatus is DRAFT.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_makes_sure_availableFrom_is_never_higher_than_availableTo(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-higher-available-from.json',
            __DIR__ . '/data/event/indexed-with-same-available-from-and-to.json',
            [
                ['warning', 'Found availableFrom but workflowStatus is DRAFT.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_adds_regions_if_there_are_any_matching(): void
    {
        $this->regionService->expects($this->once())
            ->method('getRegionIds')
            ->willReturn(
                [
                    new RegionId('prv-vlaams-brabant'),
                    new RegionId('gem-leuven'),
                ]
            );

        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-optional-fields.json',
            __DIR__ . '/data/event/indexed-with-regions.json',
            [
                ['warning', 'Missing expected field \'calendarType\'.', []],
                ['warning', 'Found availableFrom but workflowStatus is DRAFT.', []],
                ['warning', 'Missing expected field \'creator\'.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_transforms_modified_metadata_date(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-modified.json',
            __DIR__ . '/data/event/indexed-modified.json',
            [
                ['warning', 'Missing expected field \'creator\'.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_skips_wrong_created(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-wrong-created.json',
            __DIR__ . '/data/event/indexed-without-created.json',
            [
                ['error', 'Could not parse created as an ISO-8601 datetime.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_skips_wrong_modified(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-wrong-modified.json',
            __DIR__ . '/data/event/indexed-without-modified.json',
            [
                ['error', 'Could not parse modified as an ISO-8601 datetime.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_should_copy_languages_and_completed_languages_if_present_on_the_json_ld(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-languages.json',
            __DIR__ . '/data/event/indexed-with-copied-languages.json'
        );
    }

    /**
     * @test
     */
    public function it_should_copy_production_id_if_present_on_the_json_ld(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-production.json',
            __DIR__ . '/data/event/indexed-with-production.json'
        );
    }

    /**
     * @test
     */
    public function it_should_be_able_to_handle_untranslated_names_on_dummy_organizers(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-untranslated-dummy-organizer-name.json',
            __DIR__ . '/data/event/indexed-with-untranslated-dummy-organizer.json',
            [
                ['warning', 'Missing expected field \'@id\'.', []],
            ]
        );
    }

    /**
     * @test
     */
    public function it_transforms_metadata(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-metadata.json',
            __DIR__ . '/data/event/indexed-with-metadata.json'
        );
    }

    /**
     * @test
     */
    public function it_transforms_contributors(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-contributors.json',
            __DIR__ . '/data/event/indexed-with-contributors.json'
        );
    }

    /**
     * @test
     */
    public function it_transforms_completeness(): void
    {
        $this->transformAndAssert(
            __DIR__ . '/data/event/original-with-completeness.json',
            __DIR__ . '/data/event/indexed-with-completeness.json'
        );
    }

    /**
     * @test
     */
    public function it_caps_sub_event_count_to_stay_under_the_elasticsearch_nested_object_limit(): void
    {
        // Guards the ordering dependency: if SubEventCapTransformer is ever moved to run before
        // CalendarTransformer in OfferTransformer, this assertion fails because draft['subEvent']
        // won't have been written yet.
        $transformer = new EventTransformer(
            new JsonTransformerPsrLogger($this->simpleArrayLogger),
            new PathEndIdUrlParser(),
            $this->regionService,
            new GroupedByPlaceTransformer(
                $this->createMock(ElasticSearchClient::class),
                'udb3_core_read',
                'udb3_core_write',
                new PathEndIdUrlParser()
            ),
            5
        );

        $original = [
            '@id' => 'http://udb-silex.dev/event/23017cb7-e515-47b4-87c4-780735acc942',
            'mainLanguage' => 'nl',
            'languages' => ['nl'],
            'completedLanguages' => ['nl'],
            'name' => ['nl' => 'Punkfest'],
            'calendarType' => 'multiple',
            'startDate' => '2017-04-30T00:00:00+02:00',
            'endDate' => '2017-05-05T00:00:00+02:00',
            'subEvent' => [
                ['@type' => 'Event', 'startDate' => '2017-04-30T00:00:00+02:00', 'endDate' => '2017-04-30T00:00:00+02:00'],
                ['@type' => 'Event', 'startDate' => '2017-05-01T00:00:00+02:00', 'endDate' => '2017-05-01T00:00:00+02:00'],
                ['@type' => 'Event', 'startDate' => '2017-05-02T00:00:00+02:00', 'endDate' => '2017-05-02T00:00:00+02:00'],
                ['@type' => 'Event', 'startDate' => '2017-05-03T00:00:00+02:00', 'endDate' => '2017-05-03T00:00:00+02:00'],
                ['@type' => 'Event', 'startDate' => '2017-05-04T00:00:00+02:00', 'endDate' => '2017-05-04T00:00:00+02:00'],
                ['@type' => 'Event', 'startDate' => '2017-05-05T00:00:00+02:00', 'endDate' => '2017-05-05T00:00:00+02:00'],
            ],
            'workflowStatus' => 'DRAFT',
            'created' => '2017-04-22T13:33:37+02:00',
        ];

        $actual = $transformer->transform($original, []);

        $this->assertCount(5, $actual['subEvent']);
        $this->assertContains(
            [
                'warning',
                'subEvent truncated from 6 to 5 entries for '
                    . 'http://udb-silex.dev/event/23017cb7-e515-47b4-87c4-780735acc942.',
                [],
            ],
            $this->simpleArrayLogger->getLogs()
        );
    }

    private function transformAndAssert(string $givenFilePath, string $expectedFilePath, array $expectedLogs = []): void
    {
        $original = Json::decodeAssociatively(FileReader::read($givenFilePath));

        // Compare the expected and actual JSON as objects, not arrays. Some Elasticsearch fields expect an empty object
        // specifically instead of an empty array in some scenario's. But if we decode to arrays, empty JSON objects
        // become empty arrays in PHP.
        $expected = Json::decode(FileReader::read($expectedFilePath));
        $actual = Json::decode(
            Json::encode(
                $this->transformer->transform($original, [])
            )
        );

        $this->assertEquals($expected, $actual);
        $this->assertEquals($expectedLogs, $this->simpleArrayLogger->getLogs());
    }
}
