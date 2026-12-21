---
paths:
  - "src/Entity/ApiHit.php"
  - "src/EventListener/ApiHitListener.php"
  - "src/Service/ApiHitCounter.php"
  - "src/Service/ApiHitStats.php"
  - "src/Enum/ApiHitGrouping.php"
  - "src/Controller/Admin/AdminStatsController.php"
  - "src/Service/AdminMetricsService.php"
  - "templates/admin/stats/**"
  - "templates/admin/components/chart_card.html.twig"
  - "assets/charts.ts"
  - "tests/Service/ApiHit*.php"
  - "tests/Enum/ApiHitGroupingTest.php"
  - "tests/Controller/Admin/AdminStatsControllerTest.php"
---

## API traffic metrics

Per-endpoint GET traffic is counted in the `api_hit` table (entity `ApiHit`): one row per
`(bucket_hour, path)` with a `hits` counter, bucketed by **UTC hour**, where `path` is the full
request path (e.g. `/v3/holidays`, `/v2/holiday/en/day/3/1`). `ApiHitListener`
(on `kernel.terminate`, so it adds no latency to the response) calls `ApiHitCounter::count($method, $path)`,
which runs an atomic `INSERT ... ON DUPLICATE KEY UPDATE hits = hits + 1` via raw DBAL. Raw DBAL
(not the ORM) is deliberate: read-modify-write through Doctrine would race under concurrency.
Errors are caught and logged as warnings — analytics must never break a request.

What counts is the pure static `ApiHitCounter::isCountable($method, $path)`: a **GET** whose path sits
under a **known** version — the `ApiHitCounter::VERSIONS` allow-list, currently `v2`/`v3`, **which must
be widened whenever a new API version ships**, or that version's traffic silently never reaches
`/admin/stats`. A path need not resolve to a route: a 404 under `/v3` is real client traffic (a build
hitting a typo'd URL) and is counted. Excluded are paths that never targeted the API — unknown versions
(`/v543.php`, `/v999/anything`) and anything ending in `.php` (single front controller, so it is always
a scanner). Both exclusions exist because a bot walking a fixed path list would otherwise mint unbounded
`(bucket_hour, path)` rows. Admin/asset paths carry no version prefix and never match anyway.

Cardinality is bounded by the number of distinct GET paths hit per hour; query it directly: per endpoint via
`GROUP BY path`, per version via `path LIKE '/v3/%'`, per day via `GROUP BY DATE(bucket_hour), path`.

The admin UI surfaces this at `/admin/stats` (`AdminStatsController::api`, sidebar Stats → API).
`ApiHitStats::collect()` loads the raw rows for the selected window (`?days=` ∈ 1/7/30/90/365/0-for-all, default 30) and
folds them in PHP — no SQL date functions, so it stays portable across MySQL and the SQLite test DB. `ApiHitGrouping` (
`?group=` ∈ hour/day/week/month, default day) supplies the `bucket_hour` format string used as the period key; the
formats are chosen so string sort == chronological sort. Endpoints are normalized by dropping every purely numeric path
segment (`/v2/holiday/en/day/7/7` → `/v2/holiday/en/day`). The page is charts only — no stat tiles, no table. It renders
a hits-over-time line (one line per version), a hits-per-version doughnut (`versionChart`, which absorbed the stat tiles
the page used to carry: the per-version totals are its slice labels, the grand total is the card's note) and then one
doughnut per version showing how that version's traffic splits across its endpoints (`versionCharts` loops over the
versions present in the window, so a future `v4` brings its own doughnut without a template change; `ApiHitStats` hands
it `paths_by_version`, each version's endpoints already sorted busiest-first). Both `?days=` and `?group=` re-render the
page, but a doughnut has no time axis — only `?days=` changes what a doughnut shows.

The traffic line plots **whole periods only**. Data starts at the later of the window's lower edge and the first
`api_hit` row ever (`MIN(bucket_hour)`, i.e. when counting began); the period that start falls inside is dropped
unless it begins exactly there, and so is the period still in progress at "now" - including the current hour. With
data from 2026-05-18 07:00 that drops May by month, the week of May 18 by week, May 18 by day, and nothing at the
start by hour. Without it both ends of the line plot as false dips. The trimming touches only the period-keyed outputs
of `ApiHitStats::aggregate()` (`periods`, `cells`, `version_cells`, `period_totals`); the doughnut totals still
count every row. A grouping that fits no whole period into the window (`ApiHitGrouping::hasCompletePeriod`, e.g. by
week over the last day) is a disabled `<option>`, and a request for one steps down to the coarsest finer grouping
that fits (`ApiHitGrouping::orFinerWithin`) - the form keeps `?group=` when only `?days=` changes, so "by month over
the last 7 days" is reachable without picking it.

Every doughnut on the page is built by the shared `AdminStatsController::doughnut()`, which prints each slice's hit
count into that slice's label (`/v3/holidays (512)`) and puts the percentage share in a hover-only `note`. That is what
lets the page skip a table: the numbers are still readable as text, in the legend. The per-endpoint doughnuts cap at
`TOP_ENDPOINTS` (7) slices plus an "Other" bucket, and that cap is not cosmetic — a doughnut encodes its categories in
color alone and `color()` in `charts.ts` wraps modulo the palette's 8 slots, so a 9th endpoint would repeat a hue and
two slices would be indistinguishable. Keep it at (palette size - 1).

## Stats pages & charts (Admin UI)

`AdminStatsController` (`/admin/stats`) serves the three pages of the collapsible "Stats" drawer group:

- **API** (`/admin/stats`, route `admin_stats`) — API traffic, described above.
- **Holidays** (`/admin/stats/holidays`, route `admin_stats_holidays`) — holiday/translation coverage. This page
  replaced the old per-kind "Missing translations" pages: it shows fixed/floating/language/tag/missing tiles, a stacked
  bar of translated-vs-missing per language, fixed holidays per month, floating holidays per algorithm, and a table
  whose cells link into the still-existing per-language drill-down `admin_missing`
  (`/admin/missing/{kind}/{lang}`).
- **Users** (`/admin/stats/users`, route `admin_stats_users`) — reporter activity: tiles, reports-per-month line,
  reports-by-type doughnut, top-ten-reporters bar and the full reporter table with ban/unban actions.
- **Agents** (`/admin/stats/agents`, route `admin_stats_agents`, `?agent=` and `?days=` 30/90/0) — built by
  `AgentStats` from the agents' accepted submissions (`created`, `joined`) and their fates: tiles (accepted, added
  out of added + rejected, tiles waiting now), a fates doughnut with the counts in its slice labels (the API-page
  trick, so no table), source domains (host without `www.`, top `TOP_DOMAINS`) with added/rejected shares, and
  a corrections table (`AgentStats::corrections`: per field, accepted / rejected / waiting / replaced changes of
  the corrections filed in the period) and the current limit use per agent, corrections included.

Charts are Chart.js, bundled through Encore (never a CDN) and driven from `assets/charts.ts`. Templates stay
declarative: `admin/components/chart_card.html.twig` renders a `<canvas data-chart='{id}-data'>` next to a
`<script type='application/json' id='{id}-data'>` holding `{kind, labels, series}` (snake_case, like every other
Twig-embedded JSON), and the controller builds that spec. `kind` ∈ `line | bar | stacked_bar | horizontal_bar |
doughnut`. Axis labels are spelled out, never codes: languages come from ICU (`Locale::getDisplayName($code, 'en')`,
hence the `ext-intl` requirement) rather than the DB `name` column, months are full names, algorithms use
`Algorithm::label()`; reporters are keyed by UID but labelled with their name (UID only as a last-resort fallback). A
label may also be a list of strings, which Chart.js renders as one line per tick. The optional `notes` array carries
one hover-only string per category, shown under the tooltip title — that is where detail goes that would crowd the axis
(the top-reporters chart puts the reporter's e-mail there). The categorical palette in `charts.ts` is fixed-order and
validated for color-vision deficiency against the
dark admin surface — series take slots by position; never cycle, recolor or extend the hues ad hoc. Its CVD margin
sits in the floor band, which is only legal with a secondary encoding, so **every chart keeps a legend (≥ 2 series) and
its numbers reachable as text on the same page** — never color alone. In practice that text is a table under the
chart, and that is the default: do not add a chart without its table. The API page is the one deliberate exception —
its doughnuts carry the counts inside the slice labels instead, which is why they may skip the table. Copy that trick
only when the category count is small enough to keep the legend readable; otherwise write the table.

Note that `color()` in `charts.ts` wraps modulo the palette, so the "never cycle" rule is a convention the code does
not enforce — a chart with more categories than the palette's 8 slots silently repeats hues. Cap the categories
(as the API doughnuts do with `TOP_ENDPOINTS` + "Other") rather than letting a chart grow past 8.
