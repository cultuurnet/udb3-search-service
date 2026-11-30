# Calendar summary endpoint

The summaries themselves come from the [`cultuurnet/calendar-summary-v3`](https://github.com/cultuurnet/calendar-summary-v3)
library. Its README describes the calendar types and sizes, and its `docs/formatting-rules.md` the rules a
summary follows. This page only covers how the Search API exposes them.


`GET /{events|places}/{id}/calendar-summary` returns the summary of one event or place, read from
the original JSON-LD in the search index. It mirrors Entry API's endpoint with the same path, so it can
back it. Like every Search API route it needs an API key or client id.

| Parameter | Values | Default |
| --- | --- | --- |
| `language` | `nl`, `fr`, `de`, `en` | `nl` |
| `size` | `xs`, `sm`, `md`, `lg`, `xl` | `lg` |
| `hidePast` | `true`, `false` | `false` |
| `timezone` | any [PHP timezone](http://php.net/manual/en/timezones.php) | `Europe/Brussels` |

The `Accept` header picks the response type: `text/html` returns HTML, anything else plain text.
Like Entry API, only the media type before the first `;` counts, so
`Accept: text/plain; q=0.2, text/html` returns plain text. The languages use the same locales
as the `calendarSummary` embedded in search results, so both render a language identically.

An unknown `timezone` falls back to `Europe/Brussels` instead of being refused, because Entry API
never validated it and existing integrations may still send one. An id that is not an event or
place of the requested type returns a 404.

Entry API's deprecated aliases (`style`, `langCode`, `format` and `timeZone`) are not supported here,
and `style` is ignored. Entry API is expected to map them when it calls this endpoint.

## Embedded in search results

`embedCalendarSummaries[]` on `/offers`, `/events` and `/places` embeds summaries in each result, for
example `embedCalendarSummaries[]=md-text`. They use `Europe/Brussels` and hide past dates. Add
`embedCalendarSummariesHidePast=false` to include past dates, like Entry API's event exports do.

