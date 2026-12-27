---
paths:
  - "src/Controller/Agent/AgentCorrectionController.php"
  - "src/Controller/Admin/AdminCorrectionController.php"
  - "src/DTO/AgentCorrection.php"
  - "src/DTO/ProposedChange.php"
  - "src/DTO/AgentLimits.php"
  - "src/Entity/HolidayCorrection*.php"
  - "src/Enum/Correction*.php"
  - "src/Service/Correction/**"
  - "src/Service/HolidayRemover.php"
  - "src/Enum/Algorithm.php"
  - "docs/agent-instructions.md"
  - "templates/admin/corrections/**"
  - "assets/corrections.ts"
  - "assets/textDiff.ts"
  - "tests/Controller/Admin/AdminCorrectionControllerTest.php"
  - "tests/Controller/Agent/AgentCorrectionControllerTest.php"
---

## Agent corrections of stored holidays

Agents propose changes to holidays already stored; the admin decides each change in Inbox → Corrections.
The agent side lives under the same `agent` firewall as proposals (`rules/agent-proposals.md`).

Endpoints (`AgentCorrectionController`):
- `GET /agent/holidays/{fixed|floating}/{id}` - the full state (`HolidayState::toArray`: date or algorithm
  with args, country, tags, mature, every translation) plus the caller's waiting correction. No limit.
- `POST /agent/corrections` - one change set for one holiday: `{kind, id, source_url, reason, changes}`,
  `changes` from `AgentCorrection::CHANGE_KEYS` (names/descriptions/urls per language - a new language
  needs a name in the same set -, date for fixed, algorithm + args for floating, country, tags, mature,
  delete). `delete` must come alone. Verdicts: `created` / `replaced` (201), `noop` / `rejected` (200),
  422 for bad input. Changes equal to the stored value, or rejected before for that holiday by any
  agent, are dropped and listed in `dropped`.
- `GET /agent/corrections` - the caller's corrections with per-change status, `stale` (pending changes
  only - an accepted one differs from `before` by design), reject reason.
- Algorithm args follow `Algorithm::exampleArgs()`, served as `example_args` in `GET /agent/vocabulary`;
  `AlgorithmTest` resolves every example, so a new case needs one that gives a date.
- `docs/agent-instructions.md` ("Poprawki") is what the agent follows: change it with the endpoints,
  verdicts, statuses or limits.

Data: `holiday_correction` (one change set, `metadata_id` without FK - the holiday may be deleted) and
`holiday_correction_item` (one change: `before` = server snapshot at submit time, `after`, decision).
`before` is a reserved word in MySQL: its mapping quotes it, and SQLite tests would not have caught it.
Status of a change (`CorrectionItemStatus`) and of a correction (`CorrectionStatus::of`) are computed on
read, never stored; `stale` = the stored value differs from `before`. A new correction from the same agent
for the same holiday **replaces** the earlier one: its still-pending changes become `replaced`, decided
ones keep their decision.

`CorrectionService` is the only writer: `submit`, `accept` (applies the change; DELETE goes through
`HolidayRemover`, the same remover the holiday page uses; an accepted description or a new translation
row sets `aiGenerated`), `reject` (optional reason, shown to the agent). Nothing is applied without an
admin's accept, and unselected changes stay pending - no implicit rejection.

Limits (`AgentQuota`, overridable per account through `AgentLimits`): 60 filed corrections per rolling
12 h, 300 waiting, `RUNAWAY_FACTOR` x the limit of any verdict as the backstop.

Panel (`AdminCorrectionController`, `/admin/corrections`): filters status (default waiting, oldest
first) / agent / field, `?correction=` shows one. Statuses and counts come from
`CorrectionService::statuses()`, which reads the whole history without a limit; only the cards are capped
(100, "100 of 797 waiting"). In the waiting queue decided changes disappear, and so does a card with none left
(`pending_only` in the decide request); every other filter keeps them, as history. Each card renders a side-by-side diff: the server puts
both values in `data-diff-left/right`, `assets/textDiff.ts` aligns paragraphs and marks words, and
`corrections.ts` folds runs of two or more unchanged paragraphs (one kept around each change) behind a button. Decisions go
to `POST /admin/corrections/{id}/decide` (`accept` / `reject` item ids, `reason`, `confirm_delete` for a
delete), which answers the re-rendered card (empty `html` when the queue has nothing left of it).
A changed paragraph is always shown whole, also when one word changed in a long description with no line
breaks: the admin needs the context to judge the change. An algorithm change is the exception to the word diff: `AlgorithmComparison` puts both args in one key order as
formatted JSON (`data-diff-format='json'`, `jsonDiffRows`: line by line, only the changed value marked, runs of five or more
unchanged lines folded) and lists
every date that changes within 15 years, as a change may matter only years from now.
Never split the diff into sentences and never trim a
changed paragraph to the words around the change; the word marks inside it are what points at the change.
Every card with a pending change has the Accept/Reject all/selected bar and a checkbox per change, even with
a single one (the delete card keeps its own buttons). The sidebar badge is `AdminNavRuntime`'s
`corrections` count; the holiday page shows an alert while a correction of it waits.
