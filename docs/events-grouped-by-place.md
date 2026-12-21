# Events grouped by place

This document describes how `GET /events/grouped-by-place` finds the places with the most events. A map uses it to show those places with the number of events on each.

The endpoint takes the same filters as `/events` and returns the places as a paged collection, the place with the most events first. `start` and `limit` work like on `/events`: `limit` defaults to 30 and can go up to 2000. An event counts once for each place where it takes place or departs from, so places where events with accompanied transport depart show up too.

---

## The field to group on

Elasticsearch can only group on a field with doc values: a column with one value per document. A `text` field has no doc values, a `keyword` field has.

An event counts for its location and for its departure places. One terms aggregation groups on one field only, so the location and the departure places of an event have to sit in one list. That list is `groupedByPlace`, a `nested` field with one entry per place.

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

`location.mainId.keyword` was the field to group on before `groupedByPlace`. Nothing uses it anymore, but removing it changes the mapping and needs a full reindex, so it goes with the next reindex that is needed anyway.

---

## The request

Read the request from the outside in. Each layer works on what the layer around it hands over.

| Layer | Name | What it does |
|---|---|---|
| Query | | The `/events` filters. `size: 0`, because only the summary is needed. |
| Nested aggregation | `eventsGroupedByPlace` | Steps from the events into their `groupedByPlace` entries. From here on every document is one place of one event. |
| Filter aggregation | `matchingPlaces` | Keeps the entries inside the geo filters, see below. Without geo filters it is `match_all`. |
| Terms aggregation | `places` | Puts every entry in the bucket of its place, counts the bucket (`doc_count`) and keeps the `start + limit` biggest. `exclude` skips the dummy place that online events point to. |
| Top hits | `place` | Returns one entry per bucket, cut down to the place URL, name and coordinates. Every entry of a place holds the same copy, so any entry will do. |
| Filter aggregations | `locations`, `departures` | Count the entries in the bucket with `roles: location` and with `roles: departure`. |
| Cardinality | `totalPlaces` | Counts the distinct places, for `totalItems`. |

```json
{
  "size": 0,
  "track_total_hits": true,
  "query": { "…": "the /events filters" },
  "aggregations": {
    "eventsGroupedByPlace": {
      "nested": { "path": "groupedByPlace" },
      "aggregations": {
        "matchingPlaces": {
          "filter": { "match_all": {} },
          "aggregations": {
            "places": {
              "terms": {
                "field": "groupedByPlace.id",
                "size": 530,
                "exclude": ["00000000-0000-0000-0000-000000000000"]
              },
              "aggregations": {
                "place": {
                  "top_hits": {
                    "size": 1,
                    "_source": ["groupedByPlace.@id", "groupedByPlace.name", "groupedByPlace.geo_point"]
                  }
                },
                "locations": {
                  "filter": { "term": { "groupedByPlace.roles": "location" } }
                },
                "departures": {
                  "filter": { "term": { "groupedByPlace.roles": "departure" } }
                }
              }
            },
            "totalPlaces": {
              "cardinality": { "field": "groupedByPlace.id" }
            }
          }
        }
      }
    }
  }
}
```

The example asks for `start=30&limit=500`. A terms aggregation has no offset, so it returns the 530 biggest places and the controller drops the first 30.

A bucket counts entries, and an event has one entry per place with all its roles, so `doc_count` is the number of events on that place. The terms aggregation sorts on exactly that. Places with the same count are sorted on their id.

Counting is cheap: it reads one value per matching entry from the doc values. Fetching the name and coordinates loads one entry per place, so it happens `start + limit` times at most, however many events match. A later page therefore costs more than the first one.

---

## Geo filters

On `/events`, `bounds`, `coordinates` with `distance`, and `regions` filter on the coordinates of the event, which are those of its location. On this endpoint that is not enough:

- A camp in the Ardennes with a bus from Leuven would not match a map of Leuven, although it departs there.
- If it did match, its Ardennes location would get a pin on that map of Leuven.

So here these filters work on the places in `groupedByPlace` instead.

1. The controller calls `withGroupByPlace()` before the request parsers add the filters. `withGroupByPlace()` after a geo filter on the location throws, so the filters can't silently end up on the location.
2. After `withGroupByPlace()` the query builder collects the geo filters on `groupedByPlace.geo_point` instead of adding them to the query. `regions` stays a `geo_shape` query on the indexed region shape, so it means the same as on `/events`.
3. `build()` adds them as one `nested` query. All filters have to match the same place, so they can't be separate nested queries: one place could then match the region and another the bounds.
4. The same filters go into `matchingPlaces`, so only the places in the area are counted and returned.

```json
{
  "query": {
    "bool": {
      "filter": [
        {
          "nested": {
            "path": "groupedByPlace",
            "query": {
              "geo_bounding_box": { "groupedByPlace.geo_point": { "top_left": { "…": "" }, "bottom_right": { "…": "" } } }
            }
          }
        }
      ]
    }
  },
  "aggregations": {
    "eventsGroupedByPlace": {
      "nested": { "path": "groupedByPlace" },
      "aggregations": {
        "matchingPlaces": {
          "filter": {
            "geo_bounding_box": { "groupedByPlace.geo_point": { "top_left": { "…": "" }, "bottom_right": { "…": "" } } }
          },
          "aggregations": { "…": "places and totalPlaces, as above" }
        }
      }
    }
  }
}
```

With several geo filters, both places hold a `bool` with all of them as `filter` clauses. The other filters, such as `postalCode`, `addressCountry` and `locationId`, keep filtering on the location, and the events they match still count for all their departure places. The same goes for `regions:…` inside `q` or a consumer's default query: that is a term query on the precomputed regions of the location, not a geo filter, so it neither matches on the departure places nor limits the returned places.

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
      "eventCount": 4,
      "locationEventCount": 3,
      "departureEventCount": 1
    }
  ]
}
```

| API field | Comes from |
|---|---|
| `totalItems` | the `totalPlaces` cardinality: all places with at least one matching event, the places where events only depart included |
| `member[].@id` | the entry's `@id` |
| `member[].name` | the entry's `name`, or `{}` when it has none |
| `member[].geo` | the entry's `geo_point` |
| `member[].eventCount` | the bucket's `doc_count` |
| `member[].locationEventCount` | the `locations` count |
| `member[].departureEventCount` | the `departures` count |

---

## Good to know

- **`totalItems` is exact up to about 3000 places.** A cardinality aggregation is exact below its default precision threshold of 3000 and an estimate above it.
- **Some parameters are refused.** `groupBy`, `sort`, `facets`, `embed`, `embedUitpasPrices` and `embedCalendarSummaries` only shape a list of events or add facets, and the response has neither. A request with one of them gets a 404. `groupBy=productionId` would also leave the counts unchanged.
- **The places are always sorted on `eventCount`.** An event whose location is also one of its departure places counts once in `eventCount`, and in both `locationEventCount` and `departureEventCount`. So the two can add up to more than `eventCount`.
