# Calendar summaries in search results

The summaries themselves come from the [`cultuurnet/calendar-summary-v3`](https://github.com/cultuurnet/calendar-summary-v3)
library. Its README describes the calendar types and sizes, and its `docs/formatting-rules.md` the rules a
summary follows.

`embedCalendarSummaries[]` on `/offers`, `/events` and `/places` embeds summaries in each result, for
example `embedCalendarSummaries[]=md-text`. They use `Europe/Brussels` and hide past dates. Add
`embedCalendarSummariesHidePast=false` to include past dates, like Entry API's event exports do.
