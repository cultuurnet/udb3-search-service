<?php

declare(strict_types=1);

namespace CultuurNet\UDB3\Search\ElasticSearch\JsonDocument\Properties;

use CultuurNet\UDB3\Search\ElasticSearch\Client\ElasticSearchClient;
use CultuurNet\UDB3\Search\ElasticSearch\Client\ElasticSearchRequestFailed;
use CultuurNet\UDB3\Search\ElasticSearch\IdUrlParserInterface;
use CultuurNet\UDB3\Search\Json;
use CultuurNet\UDB3\Search\JsonDocument\JsonTransformer;

/**
 * Indexes the location and the departure places of an event in one list, so one aggregation can group the events on
 * both for GET /events/grouped-by-place. Only places with coordinates are added, because a place without them can't
 * be shown on a map.
 *
 * A place gets one entry per event, with all its roles. So an event whose location is also one of its departure places
 * counts once for that place, and still counts for both roles.
 */
final class GroupedByPlaceTransformer implements JsonTransformer
{
    private const ROLE_LOCATION = 'location';
    private const ROLE_DEPARTURE = 'departure';

    private const PLACE_FIELDS = ['@id', 'name', 'geo_point', 'workflowStatus', 'originalEncodedJsonLd'];

    public function __construct(
        private readonly ElasticSearchClient $elasticSearchClient,
        private readonly string $placeReadIndex,
        private readonly string $placeWriteIndex,
        private readonly IdUrlParserInterface $idUrlParser
    ) {
    }

    public function transform(array $from, array $draft = []): array
    {
        $places = [];

        if (isset($from['location']['@id'], $from['location']['geo'])) {
            $location = $this->createEntry(
                $from['location']['@id'],
                $this->getName($from['location'], $from['mainLanguage'] ?? 'nl'),
                [
                    'lat' => $from['location']['geo']['latitude'],
                    'lon' => $from['location']['geo']['longitude'],
                ],
                self::ROLE_LOCATION
            );
            $places[$location['id']] = $location;
        }

        foreach ($this->getDeparturePlaces($from['departurePlaces'] ?? []) as $departurePlace) {
            $departure = $this->createEntry(
                $departurePlace['@id'],
                $departurePlace['name'] ?? [],
                $departurePlace['geo_point'],
                self::ROLE_DEPARTURE
            );

            if (isset($places[$departure['id']])) {
                $places[$departure['id']]['roles'][] = self::ROLE_DEPARTURE;
                continue;
            }

            $places[$departure['id']] = $departure;
        }

        // Only GET /events/grouped-by-place aggregates on this field and nothing filters on it, so it is left out when
        // the event has no place with coordinates.
        if (!empty($places)) {
            $draft['groupedByPlace'] = array_values($places);
        }

        return $draft;
    }

    /**
     * Looks up the departure places in the index. A duplicate place is replaced by the place it duplicates, so one
     * place gives one entry. Deleted places and places without coordinates are left out, and so is a duplicate whose
     * canonical place can't be found. One level of duplicateOf is enough, because udb3-backend points it at the
     * canonical place of the cluster.
     *
     * @param string[] $departurePlaceIris
     * @return array[]
     */
    private function getDeparturePlaces(array $departurePlaceIris): array
    {
        $ids = array_values(array_unique(array_map(
            fn (string $iri): string => $this->idUrlParser->getIdFromUrl($iri),
            $departurePlaceIris
        )));

        $places = $this->fetchPlaces($ids);

        $canonicalIds = [];
        foreach ($places as $id => $place) {
            $duplicateOf = $this->getDuplicateOf($place);
            if ($duplicateOf !== null) {
                $canonicalIds[$id] = $duplicateOf;
            }
        }
        $places += $this->fetchPlaces(array_values(array_diff($canonicalIds, array_keys($places))));

        $departurePlaces = [];
        foreach ($ids as $id) {
            $id = $canonicalIds[$id] ?? $id;
            $place = $places[$id] ?? null;

            if ($place === null || isset($departurePlaces[$id]) || !isset($place['geo_point'])) {
                continue;
            }

            if (($place['workflowStatus'] ?? null) === 'DELETED') {
                continue;
            }

            $departurePlaces[$id] = $place;
        }

        return array_values($departurePlaces);
    }

    /**
     * Reads from the read index first. During a migration the read alias still points to the previous index, so a
     * place created since then only exists behind the write alias, and for a moment the read alias points nowhere.
     * The places that are not found are therefore looked up on the write index too.
     *
     * @param string[] $ids
     * @return array<string, array> The found places by their id
     */
    private function fetchPlaces(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        try {
            $places = $this->fetchPlacesFromIndex($this->placeReadIndex, $ids);
        } catch (ElasticSearchRequestFailed) {
            $places = [];
        }

        // An error on the write index is not caught: Elasticsearch is then in trouble and indexing the event would fail
        // too, so the event is better retried as a whole than indexed with missing departure places.
        $missingIds = array_values(array_diff($ids, array_keys($places)));
        if (!empty($missingIds)) {
            $places += $this->fetchPlacesFromIndex($this->placeWriteIndex, $missingIds);
        }

        return $places;
    }

    /**
     * @param string[] $ids
     * @return array<string, array>
     */
    private function fetchPlacesFromIndex(string $index, array $ids): array
    {
        $response = $this->elasticSearchClient->mget([
            'index' => $index,
            'body' => ['ids' => $ids],
            '_source_includes' => self::PLACE_FIELDS,
        ]);

        $places = [];
        foreach ($response['docs'] ?? [] as $doc) {
            if (($doc['found'] ?? false) === true) {
                $places[$doc['_id']] = $doc['_source'];
            }
        }

        return $places;
    }

    /**
     * Older JSON-LD can still have the name as a string, see NameTransformer.
     */
    private function getName(array $place, string $fallbackLanguage): array
    {
        $name = $place['name'] ?? [];

        if (is_string($name)) {
            return [$place['mainLanguage'] ?? $fallbackLanguage => $name];
        }

        return $name;
    }

    private function getDuplicateOf(array $place): ?string
    {
        if (!isset($place['originalEncodedJsonLd'])) {
            return null;
        }

        $jsonLd = Json::decodeAssociatively($place['originalEncodedJsonLd']);
        if (!isset($jsonLd['duplicateOf'])) {
            return null;
        }

        return $this->idUrlParser->getIdFromUrl($jsonLd['duplicateOf']);
    }

    private function createEntry(string $iri, array $name, array $geoPoint, string $role): array
    {
        return [
            'id' => $this->idUrlParser->getIdFromUrl($iri),
            '@id' => $iri,
            'name' => $name,
            'geo_point' => $geoPoint,
            'roles' => [$role],
        ];
    }
}
