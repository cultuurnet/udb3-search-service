# Project coding guidelines

See the  docs/calendar-indexing.md for the information about the calendar indexing.
See docs/location-suggestions.md for the index behind `/location-suggestions`.
See docs/events-grouped-by-place.md for how `/events/grouped-by-place` counts the events per place.

The calendar summaries come from the `cultuurnet/calendar-summary-v3` library. Change how a summary
looks in that repo, following its `docs/formatting-rules.md`. The summaries embedded in search
results are documented in docs/calendar-summary.md.

## Running tests and tooling

Always run tests, PHPStan and code style **inside the `search` Docker container** via
the `Makefile` targets — do not run `vendor/bin/*` directly on the host (the host PHP
version differs and PHPStan/PHPUnit can fail or behave differently there).

- `make test` — run the full PHPUnit suite (`composer test`).
- `make test-filter filter=<pattern>` — run a subset, e.g. `make test-filter filter=OfferSearchControllerTest`.
- `make stan` — run PHPStan (`composer phpstan`).
- `make cs` / `make cs-fix` — check / autofix code style.
- `make ci` — run the full CI pipeline (PHPStan + code style + tests); run this before pushing.

Each target shells into the container (`docker compose exec search ...`), so they also
work without a terminal.
Note: this project does not install the `phpstan-phpunit` extension, so PHPUnit
assertions (`assertNotNull`, `assertInstanceOf`, ...) do **not** narrow types for
PHPStan — avoid dereferencing a nullable return in tests (e.g. assert against a value
object instead of calling a method on a `?Type` result).

## Projections

### Naming indexed fields

An indexed field and its query parameter use the same name as the source
property in the event/place/organizer JSON. A derived boolean is computed
rather than copied, so it has no source name to follow. Give it a descriptive
name with an `is` or `has` prefix instead, like `hasChildcare` or
`isDuplicate`. The full rules live in apidocs `REVIEW.md` (Search API) and the
API design guidelines.

### Always emit optional fields in projections

When a property transformer reads an optional field from the source JSON, it
must still write the field to the indexed document — using a sensible default
when the source value is absent. Do not omit the field "because it isn't there
yet" or "because it equals the default".

Why:
- Filters and queries rely on the field being present on every document.
  A `term` filter on `false` does not match documents where the field is
  missing, so omission silently produces wrong (usually empty) result sets.
- The indexed document is the contract: consumers should not have to guess
  whether absence means `false`, `null`, or "unknown".

How to apply:
- In `Properties\*Transformer::transform`, always set `$draft[<field>] = ...`.
  Use `?? <default>` for the missing case rather than wrapping the assignment
  in an `if`.
- Mirror this in the test fixtures: every `tests/.../data/**/indexed*.json`
  carries the field even when its value is the default.
- Add the field to the ES mapping JSONs under `src/ElasticSearch/Operations/json/`.

See `ChildrenOnlyTransformer` for a minimal reference implementation.

### The schema version is derived automatically from the mapping JSONs

`src/ElasticSearch/Operations/SchemaVersions.php` computes the index name
suffix as an MD5 hash of the relevant mapping JSONs under
`src/ElasticSearch/Operations/json/`, via `SchemaVersions::udb3Core()` and
`SchemaVersions::geoshapes()`. There is nothing to bump manually.

Why:
- A hand-maintained version constant can be forgotten, which silently leaves a
  changed mapping applied to no live index. Deriving the suffix from the file
  contents makes a mapping change and a new index name/reindex inseparable.

How to apply:
- `udb3Core()` hashes `mapping_udb3_core.json`, which holds the event, place and
  organizer mappings for the core index.
- `geoshapes()` hashes `mapping_region.json`.
- Changing any of those files automatically changes the corresponding index
  name the next time it's read — no separate step required.

## Comments

### Only comment the *why*, never the *what*

A comment must explain **why** the code is written the way it is — a rationale a
reader cannot recover from the code itself. Do not add comments that merely
restate what the code does.

Why:
- The code already states what it does. A "what" comment is redundant noise that
  drifts out of date the moment the code changes, and it trains readers to stop
  trusting comments.
- The non-obvious part is almost always the reason: an ordering constraint, a
  domain rule, a workaround, a deliberate default. That is what future readers
  (and reviewers) actually need.

How to apply:
- Before keeping a comment, ask: "Does this tell the reader something the code
  cannot?" If not, delete it.
- Prefer comments that capture intent or constraints ("derive X before Y so it
  reflects the author's input, not generated data") over narration ("set X to
  false", "loop over the sub-events").
- This applies to inline comments and to prose in docblocks alike. Boilerplate
  `@param`/`@return` docblocks that match the surrounding file's idiom are fine;
  prose inside them should still be *why*.
