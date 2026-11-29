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

- **Counts can be slightly off.** Each shard sends its own top list and Elasticsearch merges them. A place just below the cut-off on one shard can end up with a count that is a bit too low.
- **`totalItems` is exact up to about 3000 places.** A cardinality aggregation is exact below its default precision threshold of 3000 and an estimate above it.
- **Some parameters are refused.** `groupBy`, `sort`, `facets`, `embed`, `embedUitpasPrices` and `embedCalendarSummaries` only shape a list of events or add facets, and the response has neither. A request with one of them gets a 404. `groupBy=productionId` would also leave the counts unchanged.
- **The places are always sorted by their number of events.**
