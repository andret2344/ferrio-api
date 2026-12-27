---
paths:
  - "src/Service/Import/**"
  - "src/Controller/Admin/AdminImportController.php"
  - "src/DTO/HolidayCandidate.php"
  - "src/DTO/HolidayDiffRow.php"
  - "src/DTO/DatedName.php"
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
  - "tests/Trait/ImportTileTrait.php"
  - "tests/Controller/Admin/AdminImportControllerTest.php"
---

## Matching a holiday name against the stored ones

Pasting lists (the `app:holiday:diff` command and the page's Paste modal, with `HolidayTextParser`) was removed on
2026-12-21: agents' proposals are the only way in. Two services in `src/Service/Import/` remain:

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
- `HolidayDiffService` - loads every Polish name once (tokens precomputed on `HolidayCandidate`) and classifies a
  `DatedName` (name + day + month) into `HolidayDiffStatus`: `EXACT`, `DATE_MISMATCH`, `FLOATING_MATCH`, `AMBIGUOUS`,
  `MISSING`. Read-only by design: it reports, it never writes. **Floating holidays sit in the same candidate pool as fixed ones** - without them, every
  floating holiday a source pinned to a concrete date ("Dzień Matki - 26 maja") would come back `MISSING` and acting on
  that would create a duplicate. On tied scores the candidate whose date also agrees wins, so the verdict never depends
  on load order.

## Holiday import page (Admin UI)

`AdminImportController` serves `/admin/import` (route `admin_import`, sidebar Inbox → New holidays) and
`/admin/import/blacklist` (`admin_import_blacklist`). Agents' proposals become **tiles** that persist in `holiday_import_candidate`
(`HolidayImportCandidate`) until settled. The page is an inbox: a list (`_row.html.twig`, filtered client-side by
name, status, source, country and month through `data-*`) beside the selected tile's detail (`_tile.html.twig`);
below 900 px the list, then the detail. The detail's head is the name, status and contributor chips; under it the
dates, the countries as text pills ("HT · Haiti" - Windows renders no flag emoji, only the letters) and, after a
vertical separator, the tags. Keys: J/K move, A adds as fixed, R rejects, C checks.

`HolidayImportService` owns the logic, reusing `HolidayDiffService` and `HolidayNameMatcher`:

- Every "same holiday?" check - stored holiday, existing tile, blacklist entry - is the matcher at
  `MATCH_THRESHOLD`, so a reworded or re-declined name lands on the existing tile instead of a new one. Never
  compare names as exact text here.
- A tile keeps every date the sources gave (`dates`, `"day.month"` => number of sources); a date counts once per
  agent and tile. Disagreeing dates stay on one tile, because the disagreement is the information.
- A tile's status (`ImportCandidateStatus`: missing / ambiguous / date_mismatch / resolved) is **computed on every
  render, never stored**, by `TileEvaluator` (one per request, `HolidayImportService::evaluator()`). Names go through
  the matcher; the **country** decides which same-name holidays may be this one: a stored holiday of another country
  than any the tile's submissions gave is a different holiday - not a match, not a close match - and is listed in
  "Same name in other countries" (`ImportTile::elsewhere`). That list also takes the `distinct_from` holidays
  of another country, so each is shown once, with an agent's answer about it under it (reason collapsed)
  and "This is it"; past three, only the answered ones stay visible and the rest fold into a `<details>`. Every
  stored holiday on a tile reads "name · date · code · country name" (the `stored` macro). "This is it" links the tile to it and drops it from `distinct_from` (a different date then
  shows as a date conflict); the rest of `distinct_from` is "Declared different". A country missing on either side (an agent that
  gave none, an international holiday) rules nothing out; a link wins over the country. Computing it on read is what makes a
  tile vanish once its holiday exists, whichever page added it;
  the price is that a rename would bring it back, so `HolidayImportService::keepSettled` links the tiles a holiday
  settles before its Polish name or country changes (the detail page's save, an accepted correction) - call it from
  any new code that changes either. Deleting a holiday does bring its tiles back: nothing says which one replaces it;
  "Add" (`[+ Fixed | + Floating]`) opens `admin_holiday_new?tile=ID`, which takes `HolidayImportService::prefill`:
  the name, the date (fixed only), the country agents gave most often, every tag, the English name agents
  gave most, and the URL the web check found - else an agent's URL, marked "not
  checked" in the form until the admin clicks Visit or edits it (`?name=&day=&month=&url=` still works by hand).
  It opens in a new tab; the page re-fetches
  that tile on return via `GET /admin/api/import/{id}`). Resolved rows stay in the table, hidden; nothing prunes them.
- Decisions: "This is it" links an ambiguous tile to a stored holiday (`linked_kind` / `linked_metadata_id`, an
  alias later proposals of that name keep); "Ignore" on a date conflict stores the *pair* `stored>source`
  (`ignored_date_pairs`), so a third date or an edited stored date brings the tile back; "Different holiday" on a
  date conflict (same country, or no country) adds to `distinct_from` every fixed holiday the matcher takes for the
  name except those on one of the tile's dates, and drops a link to them, so the tile ranks without them and gets
  "Add". The tile lists them with date and country; "Remove" deletes the row
  (it returns on the next proposal of it); "Reject" moves it to `holiday_blacklist`
  (`HolidayBlacklistEntry`, `BlacklistReason`, comment required only for `other`). An agent proposing a
  blacklisted name gets the `rejected` verdict.

"Check" on a tile calls `HolidayVerifier`, which asks through `AnthropicMessages` (`rules/holiday-detail.md`): Claude Opus 5.5 with server-side web search (`max_uses` 5) and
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

AI agents feed the tiles through `/agent/proposals`, with their own firewall and token accounts; tiles show who
submitted them (old admin pastes show the admin). Tests make tiles directly with `ImportTileTrait`. Details in
`.claude/rules/agent-proposals.md`.
