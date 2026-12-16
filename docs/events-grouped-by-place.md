# Events grouped by place

This document describes how `GET /events/grouped-by-place` finds the places with the most events. A map uses it to show those places with the number of events on each.

The endpoint takes the same filters as `/events` and returns the places as a paged collection, the place with the most events first. `start` and `limit` work like on `/events`: `limit` defaults to 30 and can go up to 2000.

---

## The field to group on

Elasticsearch can only group on a field with doc values: a column with one value per document. A `text` field has no doc values, a `keyword` field has.

`location.mainId` holds the bare UUID of the place and is a `text` field. It gets a `keyword` subfield, and the grouping uses `location.mainId.keyword`. Searches keep using `location.mainId`.

The grouping does not use `location.id`, because that field also holds the ids of duplicate places. One event would then count for several places.

Existing documents only get the subfield when they are indexed again. The index name is a hash of the mapping file, so this change creates a new index and needs a full reindex.

---

## Departure places

Events with accompanied transport also have to show up at their departure places. One terms aggregation groups on one field only, so the location and the departure places of an event have to sit in one list. That list is `groupedByPlace`, a `nested` field with one entry per place. The request above does not use it yet, it still groups on `location.mainId.keyword`.

| Property | What it holds |
|---|---|
| `id` | the bare UUID of the place, as `keyword` so it can be grouped on |
| `@id` | the URL of the place, only returned, not searchable |
| `name` | the name of the place per language, only returned, not searchable |
| `geo_point` | the coordinates of the place |
| `roles` | `location`, `departure` or both, so the events at a place and the events that depart from it can be counted apart |

`GroupedByPlaceTransformer` fills the list while an event is indexed.

- The location comes from the event JSON-LD, which embeds it.
- The departure places are only ids in the event JSON-LD. They are looked up in the place documents of the same index, all at once with one `mget`, so an event costs one extra request however many departure places it has. The place documents already hold `geo_point`.
- A departure place that is a duplicate is replaced by its canonical place, found through `duplicateOf` in its `originalEncodedJsonLd`. When that canonical place was not in the first `mget`, a second one fetches it. One place therefore gives one entry. A duplicate whose canonical place can't be found is left out. One level of `duplicateOf` is enough, because udb3-backend points it at the canonical place of the cluster.
- The `mget` reads from the read alias. During a migration that alias still points to the previous index, so a place created since then is only behind the write alias, and for a moment the read alias points nowhere while the old index is deleted. Places that are not found, or all of them when the request fails, are therefore looked up on the write alias too.
- Deleted places, unknown places and places without coordinates are left out. A place without coordinates can't be shown on the map.
- A place that is both the location and a departure place gets one entry with both roles, so the event counts once for that place.
- An event without any place with coordinates gets no `groupedByPlace`. Only this endpoint uses the field and nothing filters on it, so it is left out instead of written as an empty list.

A departure place that moves, gets renamed, is marked as a duplicate or is deleted only changes on the event when the event is indexed again. The location is kept up to date by udb3-backend, which updates the event JSON-LD when its place changes. Nothing does that for departure places.

---

## The request

Read the request from the outside in. Each layer works on what the layer around it hands over.

| Layer | Name | What it does |
|---|---|---|
| Query | | The `/events` filters. `size: 0`, because only the summary is needed. |
| Filter aggregation | `eventsGroupedByPlace` | Keeps the events with a `geo_point`. A place without coordinates can't be shown on the map, so it must not take a spot in the list. |
| Terms aggregation | `places` | Puts every event in the bucket of its place, counts the bucket (`doc_count`) and keeps the `start + limit` biggest. `exclude` skips the dummy place that online events point to. |
| Top hits | `place` | Returns one event per bucket, cut down to the place URL, name and coordinates. Every event carries a copy of its place, so any event will do. |
| Cardinality | `totalPlaces` | Counts the distinct places, for `totalItems`. |

```json
{
  "size": 0,
  "track_total_hits": true,
  "query": { "…": "the /events filters" },
  "aggregations": {
    "eventsGroupedByPlace": {
      "filter": { "exists": { "field": "geo_point" } },
      "aggregations": {
        "places": {
          "terms": {
            "field": "location.mainId.keyword",
            "size": 530,
            "exclude": ["00000000-0000-0000-0000-000000000000"]
          },
          "aggregations": {
            "place": {
              "top_hits": {
                "size": 1,
                "_source": ["location.@id", "location.name", "geo_point"]
              }
            }
          }
        },
        "totalPlaces": {
          "cardinality": { "field": "location.mainId.keyword" }
        }
      }
    }
  }
}
```

The example asks for `start=30&limit=500`. A terms aggregation has no offset, so it returns the 530 biggest places and the controller drops the first 30.

Counting is cheap: it reads one value per matching event from the doc values. Fetching the name and coordinates loads one stored event per place, so it happens `start + limit` times at most, however many events match. A later page therefore costs more than the first one.

---

## The response

The response is the same paged collection as `/events`, with places as members.

```json
{
  "@context": "http://www.w3.org/ns/hydra/context.jsonld",
  "@type": "PagedCollection",
  "itemsPerPage": 30,
  "totalItems": 1250,
  "member": [
    {
      "@id": "https://io.uitdatabank.be/place/<uuid>",
      "name": { "nl": "Het Depot" },
      "geo": { "latitude": 50.88, "longitude": 4.70 },
      "eventCount": 3
    }
  ]
}
```

| API field | Comes from |
|---|---|
| `totalItems` | the `totalPlaces` cardinality: all places with at least one matching event and coordinates |
| `member[].@id` | the example event's `location.@id` |
| `member[].name` | the example event's `location.name`, or `{}` when it has none |
| `member[].geo` | the example event's `geo_point` |
| `member[].eventCount` | the bucket's `doc_count` |

---

## Good to know

- **`totalItems` is exact up to about 3000 places.** A cardinality aggregation is exact below its default precision threshold of 3000 and an estimate above it.
- **Some parameters are refused.** `groupBy`, `sort`, `facets`, `embed`, `embedUitpasPrices` and `embedCalendarSummaries` only shape a list of events or add facets, and the response has neither. A request with one of them gets a 404. `groupBy=productionId` would also leave the counts unchanged.
- **The places are always sorted by their number of events.**
