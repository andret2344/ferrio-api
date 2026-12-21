---
paths:
  - "src/Service/Import/**"
  - "src/Command/HolidayDiffCommand.php"
  - "src/Controller/AdminImportController.php"
  - "src/DTO/HolidayCandidate.php"
  - "src/DTO/HolidayDiffRow.php"
  - "src/DTO/ParsedHoliday.php"
  - "src/DTO/ImportResult.php"
  - "src/DTO/ImportTile.php"
  - "src/Entity/HolidayImportCandidate.php"
  - "src/Entity/HolidayBlacklistEntry.php"
  - "src/Entity/HolidayImportSubmission.php"
  - "src/Enum/HolidayDiffStatus.php"
  - "src/Enum/ImportCandidateStatus.php"
  - "src/Enum/BlacklistReason.php"
  - "config/prompts/verify_*.txt"
  - "templates/admin/import/**"
  - "assets/holidayImport.ts"
  - "tests/Service/Import/**"
  - "tests/Command/HolidayDiffCommandTest.php"
  - "tests/Controller/AdminImportControllerTest.php"
---

## Holiday import diff (CLI)

`app:holiday:diff` (`HolidayDiffCommand`) takes text pasted from a holiday blog or forum - a file argument, or STDIN -
and reports each line against the stored **Polish** holidays. It is **read-only and stays that way**: those sources
carry typos, duplicates and invented holidays, so the decision to store a row is manual. Three services in
`src/Service/Import/`:

- `HolidayTextParser` - text to `ParsedHoliday[]`. Reads `1 stycznia`, `14. marca`, `01.01`, `01.01.2026`, `5 V`, and
  bare list items (`1. …`) under a month heading, which sets the month context for the lines that follow. A trailing
  year is swallowed by the date match so it never lands in the name; the name is cut at the first sentence break,
  because blogs run the description straight on from it. **One line can yield several holidays** - sources routinely
  comma-separate them under one date ("1 stycznia - Dzień Emo, Światowy Dzień Pokoju, Światowy Dzień Kaca"), including
  with the repeated head elided ("Światowy Dzień Celnictwa, Transplantologii", which still matches because the elided
  words are exactly the ones the matcher drops as noise). Parenthesised asides are cut before the split, since they
  carry commas and dates of their own ("obchodzony także 24 czerwca"). The same split would also chop a prose sentence
  into fragments, so `isName()` throws those away: a name is capitalised, under `MAX_NAME_LENGTH`, and free of the
  `PROSE_WORDS` clause markers. Two rules make the output trustworthy: a line that reads as a date but fails validation
  comes back **unparsed** (`day`/`month` null) rather than repaired, and a line with no date shape at all is dropped
  **silently** - blog prose is mostly such lines and reporting them would bury the rest. That also covers recurrence
  phrases ("trzeci czwartek listopada"): they are floating holidays and no fixed date is invented for them.
- `HolidayNameMatcher` - pure and static, so it unit-tests on plain strings. `normalize()` folds Polish diacritics,
  `stem()` strips the inflectional ending (sources disagree on case - "Dzień Kota" vs "Święto Kotów" - and plain edit
  distance does not survive that), then noise stems (`swiatow`, `dzien`, `swiet`, …) are dropped, without which every
  holiday scores highly against every other one. Prepositions go by a `STOP_WORDS` list, never a length cut-off -
  short words can be the whole content of a name ("Dzień Pi"). A name made only of noise words keeps them, but a noise
  stem pairs exactly or not at all, since `dzien` is one edit from `dziec` (Dzieci). Score is the Dice coefficient over the surviving stems, paired greedily
  with an edit tolerance of one (two only from `TWO_EDIT_LENGTH` = 10 characters up) and a required two-character
  common prefix. Both guards exist because Polish declension gives unrelated words the same ending, so stems collide at
  the tail while never diverging at the head - `kierowc` / `wiezowc` was two edits apart over seven characters and
  scored 0.67 before they were added. `MATCH_THRESHOLD` 0.85, `CANDIDATE_THRESHOLD` 0.5. Matching is done in PHP, never SQL:
  MySQL's only fuzzy operator is `SOUNDEX`, which encodes English phonetics and is worthless for Polish.
- `HolidayDiffService` - loads every Polish name once (tokens precomputed on `HolidayCandidate`, since the diff is an
  N x M comparison) and classifies into `HolidayDiffStatus`: `EXACT`, `DATE_MISMATCH`, `FLOATING_MATCH`, `AMBIGUOUS`,
  `MISSING`, `UNPARSED`. **Floating holidays sit in the same candidate pool as fixed ones** - without them, every
  floating holiday a source pinned to a concrete date ("Dzień Matki - 26 maja") would come back `MISSING` and acting on
  that would create a duplicate. On tied scores the candidate whose date also agrees wins, so the verdict never depends
  on load order.

`--all` also lists the exact matches; `--json` prints every row (snake_case keys) instead of the report.

## Holiday import page (Admin UI)

The panel counterpart of `app:holiday:diff`, and the one meant for real use: holidays are edited on production only,
so the comparison has to run against the production database, which the CLI on a dev machine does not have.
`AdminImportController` serves `/admin/import` (route `admin_import`, sidebar Inbox → New holidays) and
`/admin/import/blacklist` (`admin_import_blacklist`). Agents' proposals and the admin's pastes (a modal behind
the toolbar's Paste button; no URL fetching, on purpose: a server-side fetch drags in page chrome, fails behind
Cloudflare and would need SSRF guards) become **tiles** that persist in `holiday_import_candidate`
(`HolidayImportCandidate`) until settled. The page is an inbox: a list (`_row.html.twig`, filtered client-side by
name, status, source, country and month through `data-*`) beside the selected tile's detail (`_tile.html.twig`);
below 900 px the list, then the detail. The detail's head is the name, status and contributor chips; under it the
dates, the countries as text pills ("HT · Haiti" - Windows renders no flag emoji, only the letters) and, after a
vertical separator, the tags. Keys: J/K move, A adds as fixed, R rejects, C checks.

`HolidayImportService` owns the logic, reusing `HolidayTextParser`, `HolidayDiffService` and `HolidayNameMatcher`:

- Every "same holiday?" check - stored holiday, existing tile, blacklist entry - is the matcher at
  `MATCH_THRESHOLD`, so a reworded or re-declined name lands on the existing tile instead of a new one. Never
  compare names as exact text here.
- A tile keeps every date the sources gave (`dates`, `"day.month"` => number of pastes); a date counts once per
  paste. Disagreeing dates stay on one tile, because the disagreement is the information.
- A tile's status (`ImportCandidateStatus`: missing / ambiguous / date_mismatch / resolved) is **computed on every
  render, never stored**, by `TileEvaluator` (one per request, `HolidayImportService::evaluator()`). Names go through
  the matcher; the **country** decides which same-name holidays may be this one: a stored holiday of another country
  than any the tile's submissions gave is a different holiday - not a match, not a close match - and is listed in
  "Same name in other countries" (`ImportTile::elsewhere`). That list also takes the `distinct_from` holidays
  of another country, so each is shown once, with an agent's answer about it under it (reason collapsed)
  and "This is it", which links the tile to it and drops it from `distinct_from` (a different date then
  shows as a date conflict); the rest of `distinct_from` is "Declared different". A country missing on either side (a paste, an
  international holiday) rules nothing out; a link wins over the country. Computing it on read is what makes a
  tile vanish once its holiday exists, whichever page added it;
  "Add" (`[+ Fixed | + Floating]`) opens `admin_holiday_new?tile=ID`, which takes `HolidayImportService::prefill`:
  the name, the date (fixed only), the country agents gave most often, every tag, the merged description in
  both languages marked AI-generated, and the URL the web check found - else an agent's URL, marked "not
  checked" in the form until the admin clicks Visit or edits it (`?name=&day=&month=&url=` still works by hand).
  It opens in a new tab; the page re-fetches
  that tile on return via `GET /admin/api/import/{id}`). A paste deletes resolved rows unless they hold a decision.
- Decisions: "This is it" links an ambiguous tile to a stored holiday (`linked_kind` / `linked_metadata_id`, an
  alias remembered across pastes); "Ignore" on a date conflict stores the *pair* `stored>source`
  (`ignored_date_pairs`), so a third date or an edited stored date brings the tile back; "Different holiday" on a
  date conflict (same country, or no country) adds to `distinct_from` every fixed holiday the matcher takes for the
  name except those on one of the tile's dates, and drops a link to them, so the tile ranks without them and gets
  "Add". The tile lists them with date and country; "Remove" deletes the row
  (it returns on the next paste mentioning it); "Reject" moves it to `holiday_blacklist`
  (`HolidayBlacklistEntry`, `BlacklistReason`, comment required only for `other`). Blacklisted names are skipped
  on later pastes and reported in a collapsed "Skipped N previously rejected" list - never dropped silently.

"Check" on a tile calls `HolidayVerifier`: Claude Opus 5.5 with server-side web search (`max_uses` 5) and
`fallbacks: "default"` (beta `server-side-fallback-2026-07-01`), one holiday per request - a whole list would not
fit in one HTTP request. The prompt (`config/prompts/verify_system.txt`) grades confidence by the **origin and
independence** of the sources, not their count, because holiday blogs copy one another. Each source in the stored
verdict is flagged `searched` when the web search really returned that page (`WebSearchResults`, same reason as in
the generator: the answer carries no citations); the others - URLs the model wrote down without finding them - render
as "unconfirmed". The action releases the session after the CSRF check and before calling the verifier, as the generator does
(`rules/holiday-detail.md`); otherwise a batch of checks runs one at a time and blocks the panel. The verifier is injected into the `verify` action only, so the other pages never build an HTTP
client. Tile actions answer `{html, row}` - the detail and the list row re-rendered from
`admin/import/_tile.html.twig` and `_row.html.twig`, both `null` when the tile is gone - and
`assets/holidayImport.ts` only swaps them in.

AI agents feed the same tiles through `/agent/proposals`, with their own firewall and token accounts;
tiles show who submitted them. Details in `.claude/rules/agent-proposals.md`.
