---
paths:
  - "src/Controller/Admin/AdminController.php"
  - "src/Controller/Admin/AdminApiController.php"
  - "src/Controller/Admin/GenerateDescriptionController.php"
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

`GenerateDescriptionController` (`POST /admin/api/generate`) calls the Anthropic API (Claude Sonnet 4.6) to generate
holiday content. It accepts `{name, type?, language?}` plus the date - `{day, month}` for a fixed holiday,
`{algorithm, algorithm_args}` for a floating one - and returns `{result, sources, date_note}` (or `{error}`). A floating
holiday has no date of its own (the page used to send `1.01` for all of them), so `describeDate()` gives the prompts
its rule as written (`Algorithm::label()` plus the JSON args) and the date `AlgorithmResolver` computes for the
current year, or a note that the rule gives none. The Polish description prompt also asks for a `DATE: ok | <note>`
line comparing that date or rule with the sources; a note comes back as `date_note` and is shown under the
description (`.ai-date-note`) - **never applied**: blogs disagree, the date stays the admin's call. `sources` (at most `MAX_SOURCES`, each `{url, title, recommended}`) are pages the web search actually
returned: first the one the model names on the `SOURCE: <url>` last line the description prompts ask for -
`recommended`, and only when the search really returned it (`WebSearchResults::find`, which tolerates a trailing
slash) - then other results in search order. The `SOURCE` and `DATE` lines are always cut off the text, in either
order (`splitControlLines`), and the text of every type then goes through `PlainPunctuation` (`„”“` -> `"`, `’‘‚` -> `'`,
every dash -> `-`, `…` -> `...`; guillemets stay) - in code, because a prompt rule only makes the marks rarer. **Do not go back to
citations:** `web_search_20260209` filters its results through code execution and the answer written from that output
carries no citations at all, so the result blocks (`WebSearchResults::collect`, accumulated across `pause_turn`
continuations) are the only record of what the search found. The prompts ask for the text between `<result>` tags and
`taggedResult()` keeps only that, so a remark before it ("I have enough information...") no longer costs the whole paid
answer; an answer without tags is judged whole. Last, `GeneratedTextGuard` decides whether the answer is a text at all: a refusal,
working notes ("Here is the final description:", `---`), letters of another alphabet inside words, and - in the
controller - an answer cut off by `max_tokens` or a name with an explanation come back as `{error}` with the reason,
never as `result`. All of these were once saved as public descriptions. The prompts give the model a `REFUSED: <reason>`
line to refuse with. A translation also sends `source_name` and `source_description` (the Polish text): a foreign name
alone is ambiguous and gave descriptions of other holidays; the prompt uses them to identify the holiday, not as facts.
`sources` is empty for `type: name` - the link belongs to
the description, not to a translated name. `type`
selects the prompt set: `description_pl` (default, Polish description), `description` (English-style description), or
`name` (translates a Polish holiday name into the target `language`). The system prompts enforce Ferrio's copywriting
style (150-250 words, informative tone) and live in `config/prompts/`. The API key is configured via `ANTHROPIC_API_KEY`
env var. Every request carries Anthropic's server-side web search (`web_search_20260209`, `max_uses` 3) and the system
prompts tell Claude to look the holiday up before writing, so descriptions and translated names rest on what the web
says rather than on recall; web search must be enabled for the organization in the Claude Console, or the request
fails. That has three consequences in the code: the answer is the run of `text` blocks after the last search (earlier
text is the model announcing a search, and the answer may arrive in several blocks); a `pause_turn` is resumed
up to `MAX_CONTINUATIONS` times by sending the paused content back; and the HTTP timeout is raised to 180 s, because a
non-streaming request with searches stays silent far longer than the client's 60 s default. PHP's own `max_execution_time`
(30 s, waiting included) would end the request sooner, so both callers raise it with `AnthropicTimeLimit::allow` before every
call; a new caller must too. A connection that fails or times out comes back as `{error}` and is logged. Both Anthropic
callers (this one and `HolidayVerifier`) put `cache_control` on the system prompt - not for the prompt, which is short, but
because one marker makes the API cache search results between the steps of the same request. That saves from the second
search on and costs a little extra with one; `AnthropicUsageLog` writes the tokens, cache reads/writes and searches of
every answer to `var/log/ai_usage.log` in production (in dev to the main log) to check it. Before calling
Anthropic it releases the session (`$request->getSession()->save()`): sessions are locked files, and one left open
would stall every other request of the admin's browser for those minutes. The detail page's Source description and per-translation sections each have AI sparkle buttons. The shared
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
fills the field. A page the model names is no proof the text rests on it, which is why the admin opens and picks it.
A "Visit URL" link next to the field appears only while the value matches a deliberately loose `https?://`
pattern (`VISIT_URL_PATTERN` in `holidayDetail/UrlField.ts`). Rows the admin creates store an empty URL as `''`, as they always
have.
