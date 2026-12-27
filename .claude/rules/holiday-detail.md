---
paths:
  - "src/Controller/Admin/AdminController.php"
  - "src/Controller/Admin/AdminApiController.php"
  - "src/Controller/Admin/GenerateDescriptionController.php"
  - "src/Service/Generator/**"
  - "src/Service/WebSearchResults.php"
  - "src/Service/GeneratedTextGuard.php"
  - "src/Service/AnthropicUsageLog.php"
  - "src/Service/AdminMetricsService.php"
  - "config/prompts/**"
  - "templates/admin/holiday_detail.html.twig"
  - "templates/admin/fixed.html.twig"
  - "templates/admin/floating.html.twig"
  - "assets/holidayDetail.ts"
  - "assets/holidayDetail/**"
  - "tests/assets/holidayDetail*"
  - "assets/aiGenerate.ts"
  - "templates/admin/components/holiday_*"
  - "assets/rowNavigation.ts"
  - "assets/holidayList.ts"
  - "src/DTO/HolidayCompleteness.php"
  - "tests/Controller/Admin/GenerateDescriptionControllerTest.php"
  - "tests/Service/GeneratedTextGuardTest.php"
  - "tests/Controller/Admin/AdminApiControllerTest.php"
---

## Holiday list & detail pages (Admin UI)

List views (`/admin/fixed/{month}` for fixed, `/admin/floating` for floating) are read-only summaries. Each row is a
button linking to the **holiday detail page** at `/admin/holiday/{kind}/{id}` (kind ∈ `fixed` | `floating`). Each row
shows its tags under the name and a status badge: a green tick, or a yellow warning with the number of gaps and the
details in a tooltip (`HolidayCompleteness`, from `AdminMetricsService::completeness`). A translation counts only with
both a name and a description - `AdminMetricsService::completeRow` is the one definition, shared with `/admin/missing`,
the dashboard and the stats; `translationCountsByLanguage` counts every row, because the language delete warns with it.
Everything right of the date/algorithm column is `components/holiday_cells.html.twig` for both lists. The row menu
(open in new tab, convert, delete) deletes through `assets/holidayList.ts` and the detail page's endpoint. Each list view has an "Add holiday" button in the
topbar that links to `/admin/holiday/{kind}/new` (the fixed page passes the current month as `?month=N` so the new
page pre-fills it). There is no separate translate page — translation editing lives on the detail page.

The detail page (`templates/admin/holiday_detail.html.twig`) handles both edit and create flows. In edit mode the URL
is `/admin/holiday/{kind}/{id}`; in create mode it is `/admin/holiday/{kind}/new` with an `isNew` Twig flag that
swaps the save URL to `POST /admin/api/holiday/{kind}` (create endpoint) instead of
`POST /admin/api/holiday/{kind}/{id}` (save endpoint). In create mode the Save button enables as soon as the Polish
source name is non-empty (instead of tracking dirty state), and on success the JSON response includes a `redirect`
URL pointing to the new detail page — the frontend navigates there so subsequent saves go through the regular edit
flow. Three sections: Metadata (date for fixed; algorithm + algorithm args JSON for floating; country, mature switch,
tag picker for both), Source (Polish name + description; AI sparkle button only on the description — there is no AI
generation for the Polish name since Polish IS the source from which everything else is translated), and Translations
(dynamic rows for every non-Polish language present in the DB, with an "Add translation" dropdown for unused languages
and a × to delete a translation). The "Add translation" dropdown auto-closes after a pick and the button hides itself
once every language has been added. Save (in edit mode: `POST /admin/api/holiday/{kind}/{id}`) is a single
CSRF-protected JSON call that upserts the metadata + the PL source row + every dirty/added/removed translation in one
transaction. Translation rows whose name and description both come in empty are deleted server-side. The frontend
(`assets/holidayDetail/`, components after `rules/typescript.md`: `DetailPage` composes `MetadataPanel`,
`SourcePanel` and `TranslationsPanel` of `TranslationSection`s, with `TagPicker` and `UrlField`) tracks dirty state across all sections and only enables Save when something has changed.
In edit mode the actions row also exposes a Delete button (red, bottom-left) that opens a yes/no confirmation modal;
on confirm the frontend POSTs `/admin/api/holiday/{kind}/{id}/delete` (CSRF-protected) which removes the metadata in
a transaction — related holiday translations, error reports, and tag join rows cascade via Doctrine/DB constraints;
suggestion FKs pointing at the holiday are nullified first.

The detail page topbar also exposes a three-dot menu (edit mode only) with a "Convert to {opposite kind}" action.
The link points at `/admin/holiday/{otherKind}/new?from={kind}&fromId={id}`; `holidayNew` reads those query params
and pre-fills source name/description, all translations, country, mature flag, and tags from the original metadata.
Date (for fixed) / algorithm + algorithmArgs (for floating) are intentionally left blank — the user must fill them
before saving. Conversion is non-destructive: it copies into a brand-new metadata row of the opposite kind, leaving
the original untouched.

### AI generation

A description takes two requests, because one would outlive the 300 s after which nginx and the host's Apache cut it:

1. `POST /admin/api/generate/facts` - `FactFinder`: the model searches, opens pages (`web_fetch`) and returns facts as JSON,
   each `{claim, quote, url}`. `FetchedPages` drops in code every fact whose quote is not on a page that was really opened
   (compared as lower-case words, so links, footnotes and punctuation do not matter), and `FactFinder` drops one whose claim
   names a year the quote lacks. Returns `{facts, rejected, sources, date_note}`; no confirmed fact is an `{error}`.
2. `POST /admin/api/generate` with those `facts` - `DescriptionWriter`: writes without any web access, then a separate
   request (`check_system.txt`) lists sentences the facts do not cover. They go back to the writer once; what is still uncovered
   comes back as `unsupported` (`null` when the check itself failed - the paid text is returned anyway).

Both tools of `FactFinder` are called with `allowed_callers: ['direct']`. **Do not go back to the default** (code execution): the
model would read filtered output, and its quotes would no longer be comparable with the pages in the response. A PDF arrives as
base64 and cannot be checked, so it counts as not opened. `sources` (at most `MAX_SOURCES`) are the pages the facts come from, the
holiday's own Source URL `recommended` when a fact stands on it (else the page with most facts), then other search results. The
page sends its Source URLs as `source_urls` (at most `MAX_SAVED_URLS`, without PDFs and addresses over web fetch's 250 characters) and the model opens them before it searches; they go in
the user message, as web fetch refuses an address that stands only in the system prompt. `date_note` says where the sources disagree with the date - shown,
**never applied**.

The page keeps the facts in `FactStore` (`assets/holidayDetail/FactStore.ts`): Polish and every translation are written from the
same ones, so they cannot contradict each other and the search is paid once. A changed Source URL does not ask anew: picking a
suggested page between two languages would pay for the search twice. A changed Polish name, date or country, a failed
search and "Search again and rewrite" ask anew. The `.fact-report` block under a description shows the uncovered sentences and the
folded facts with links.

`type: name` (translates the Polish name, one request with its own web search) needs no facts; it also sends `source_name` and
`source_description`, as a foreign name alone is ambiguous. For descriptions the Polish text is ignored on purpose: it would be a
second, unconfirmed source.

`AnthropicMessages` is the only way to Anthropic, for the generator and the import "Check" (`HolidayVerifier`): model, effort, fallbacks, `pause_turn` (everything produced so far
goes back as one assistant message), time budget per turn, `AnthropicTimeLimit::allow` before every call (PHP's own 30 s
limit), errors as `AnthropicFailure` with a sentence for the admin. A request's budgets must add up to less than the web
server's 300 s. The controller releases the session (`$request->getSession()->save()`) first: sessions are locked files.
Web search and web fetch must be enabled for the organization in the Claude Console, or the request fails.

A floating holiday has no date of its own, so `describeDate()` gives the prompts its rule as written and the date it gives this
year. The text is taken from between `<result>` tags (`TaggedAnswer`), then goes through `PlainPunctuation::apply`,
`GeneratedTextGuard` (refusal, working notes, letters of another alphabet - reported as `{error}`, never returned) and
`PlainPunctuation::withoutEmphasis` (`*title*` -> `title`; after the guard, which reads those asterisks). The style rules
(`description_style*.txt`, 60-250 words, as long as the facts allow) are shared with agents through `/agent/vocabulary`, so
the generator's own contract stays in `description_system*.txt`. **Do not put a minimum of 150 words or required curiosities
back**: that is what made the model fill gaps with inventions.

`AnthropicUsageLog` writes tokens, cache reads/writes, searches and fetches of every answer to `var/log/ai_usage.log` in production,
by purpose (`facts`, `description_pl`, `description`, `check`, `name`, `verify`). `cache_control` on the system prompt makes the API
cache search results and pages between the steps of the same request.

The detail page's Source description and per-translation sections each have AI sparkle buttons. The shared
component lives in `assets/aiGenerate.ts` — `GenerateButton` takes an optional `enabled: () => boolean`
predicate and derives `disabled` in `render()` from it and from whether its request runs. While a generation
runs, its button and the field it writes into (lent to it as `target`) stay disabled and no `render()` can
release them (any change on the page re-renders every button); only the answer does. While any generation
runs, `DetailPage` also locks Save, Delete and Cancel (`#detail-cancel`) and `beforeunload` asks before leaving:
a reload or navigation would lose the answer, which is paid for either way. The panels wire the following
predicates through a `GenerateContext`, and `DetailPage` re-renders every button on any change:

- **All AI buttons** require the date to be fully set: for fixed, both day and month are non-empty; for floating,
  `algorithmArgs` is non-empty.
- **Translation name buttons** (per language) additionally require the Polish source name — they translate FROM Polish,
  so without a source name there is nothing to translate.
- **Description buttons** (Source PL and per-language) additionally require the name in the SAME language to be
  present — descriptions are generated about a specific holiday name, and the prompts expect a name in the target
  language.

The Source section and every translation also carry a **Source URL** field, the holiday row's existing `url` column -
already served publicly by v2 and v3, so it needs no API change. The page prefills it from the DB. A description AI
button **never writes into it**: it lists the returned `sources` under the field (`.url-suggestions`, built in
`aiGenerate.ts` with `textContent`, never markup), the model's pick marked "AI pick", each with Visit and Use. Only Use
fills the field: the admin opens the page and picks it.
A "Visit URL" link next to the field appears only while the value matches a deliberately loose `https?://`
pattern (`VISIT_URL_PATTERN` in `holidayDetail/UrlField.ts`). Rows the admin creates store an empty URL as `''`, as they always
have.
