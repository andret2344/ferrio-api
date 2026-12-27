---
paths:
  - "src/Service/Algorithm/**"
  - "src/Service/AlgorithmResolver.php"
  - "src/Enum/Algorithm.php"
  - "src/Entity/FloatingHolidayMetadata.php"
  - "src/Entity/Script.php"
  - "src/Service/HolidayServiceV3.php"
  - "tests/Service/AlgorithmResolverTest.php"
  - "templates/admin/holiday_detail.html.twig"
  - "assets/holidayDetail.ts"
  - "assets/holidayDetail/MetadataPanel.ts"
---

## Algorithm Resolver (v3)

Floating holiday dates in v3 are computed by polymorphic resolver classes in `src/Service/Algorithm/`, each implementing
`AlgorithmResolverInterface`. The `Algorithm` enum maps each case to its resolver class via `resolverClass()`.
`AlgorithmResolver` is a thin factory using Symfony's `#[AutowireLocator]` to inject all resolvers via a
`ServiceLocator`. `Algorithm::label()` is the human name ("N-th day of week in month") shown everywhere in the admin UI
(the floating holiday form's `<select>`, the algorithm chart); the snake_case case value stays the wire format — DB
column, JSON payloads, `<option value>` — so add a label whenever you add a case.

Available algorithms with v2 `args` → v3 `algorithmArgs` mapping (dayOfWeek uses ISO 1-7, Mon-Sun):

- `nth_day_of_week_in_month` — nth occurrence of a weekday in a month. v2: `[month, dayOfWeek, nth]` → v3:
  `{"nth": 4, "dayOfWeek": 4, "month": 11}` (4th Thursday of November = Thanksgiving)
- `last_nth_day_of_week_in_month` — nth-to-last occurrence of a weekday in a month. Same keys as above:
  `{"nth": 1, "dayOfWeek": 1, "month": 5}` (last Monday of May = Memorial Day)
- In all three `nth` algorithms (also `nth_day_then_next_day_of_week`) `nth` 5 gives no date (null) in a year whose month
  has only four such days.
- `first_day_of_week_after_date` — first weekday on or after a date. v2: hardcoded in script → v3:
  `{"dayOfWeek": 6, "month": 5, "day": 19}` (first Saturday on or after May 19). Optional `"inclusive": false` to
  exclude the start date.
- `last_day_of_week_before_date` — last weekday on or before a date. v2: hardcoded in script → v3:
  `{"dayOfWeek": 5, "month": 3, "day": 20}` (last Friday on or before March 20). Optional `"inclusive": false` to
  exclude the start date.
- `nearest_day_of_week_to_date` — weekday nearest to a given date. `{"dayOfWeek": 6, "month": 6, "day": 17}`
  (Saturday nearest June 17). Forward/backward distances can never tie (they sum to 7), so the result is always
  unambiguous; it may cross month or year boundaries.
- `nth_day_then_next_day_of_week` — finds nth weekday, then the next occurrence of another weekday after it. v2:
  `[month, dayOfWeek, nth, after]` → v3: `{"nth": 1, "dayOfWeek": 1, "month": 7, "afterDayOfWeek": 2}` (Tuesday after
  the 1st Monday of July)
- `leap_year_date` — returns different dates for leap/non-leap years.
  `{"leapDay": 29, "leapMonth": 2, "nonLeapDay": 1, "nonLeapMonth": 3}` (Feb 29 in leap years, Mar 1 otherwise)
- `easter_offset` — a fixed number of days before/after Easter Sunday, for movable feasts tied to Easter.
  `{"offset": 60}` (Easter + 60 days = Corpus Christi / Boże Ciało). Negative offsets go backwards
  (`{"offset": -46}` = Ash Wednesday). Easter itself is computed via PHP's `easter_days()`; the offset may cross
  month or year boundaries.
- `earth_hour` — last Saturday of March, shifted back one week if it would fall on Holy Saturday. Takes no args:
  `{}`. (Uses `easter_days()` to detect the Holy Saturday clash.)
- `hardcoded_dates` — year-to-date lookup, for holidays with no algorithmic pattern.
  `{"2024": "12.9", "2025": "20.9", "2026": "19.9"}` (year keys map to `day.month` strings). Returns null for missing
  years.
- `fixed_date_with_changes` — a default month/day that changes from a given year onward (e.g. a holiday whose official
  date was moved). `{"defaultDay": 6, "defaultMonth": 4, "changes": [{"fromYear": 2023, "day": 23, "month": 4}]}`
  (April 6 before 2023, April 23 from 2023 on). `changes` are applied in order; the last matching `fromYear` wins.

`AlgorithmResolver::argsErrors` decides whether args may be stored, for the admin form and agent corrections alike.
First the structure: each resolver's `argsRules()` (built from `ArgRules`) names every key with its type and range, and
unknown keys are refused - a new key has to be added there too. Then the date: the args must give one this year or next,
so a `hardcoded_dates` holiday whose dates have run out cannot be saved, whatever is edited, until a date is added.
Blank args are refused, except for an algorithm with `takesArgs()` false (Earth Hour), stored as empty args. Rows older than
these checks may hold null or args that no longer pass.

`algorithmArgs` is a JSON column and a PHP array. MySQL drops the formatting and reorders the keys, and empty args are
`[]` in PHP, so show them only through the `json_pretty` Twig filter, which prints `{}`. Common pitfalls: JSON keys must always be quoted strings (e.g., `"2026"` not
`2026`) and trailing commas are not allowed.
