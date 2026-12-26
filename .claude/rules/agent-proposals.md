---
paths:
  - "config/packages/security.yaml"
  - "src/Controller/Agent/AgentProposalController.php"
  - "src/Controller/Admin/AdminImportController.php"
  - "src/Command/Agent/**"
  - "src/DTO/AgentProposal.php"
  - "src/Entity/AgentAccount.php"
  - "src/Entity/AgentAccountEvent.php"
  - "src/Controller/Admin/AdminAgentController.php"
  - "templates/admin/agents/**"
  - "assets/agents.ts"
  - "tests/Controller/Admin/AdminAgentControllerTest.php"
  - "src/Entity/HolidayImportSubmission.php"
  - "src/Security/Agent*.php"
  - "src/EventListener/AgentErrorListener.php"
  - "docs/agent-instructions.md"
  - "src/Service/Agent/**"
  - "config/prompts/description_*.txt"
  - "tests/Controller/Agent/AgentProposal*.php"
  - "src/Service/Import/HolidayImportService.php"
  - "templates/admin/import/**"
  - "tests/Security/AgentIsolationTest.php"
---

# Agent proposals (`/agent/*`)

AI agents (the first is OpenAI's Dot) propose **fixed** holidays for the import page through
`POST /agent/proposals`; `GET /agent/proposals` lists the caller's own proposals;
`GET /agent/vocabulary` gives the countries, tag slugs, languages, algorithms (with `example_args`) and the description style
for corrections (`config/prompts/description_style*.txt`, the part of the generator's prompt without its DATE/SOURCE
output contract - the generator pulls it in with `{file:...}`). No edit (resubmitting appends), no read access to tiles
or other agents.
`docs/agent-instructions.md` is the text the user pastes into an agent: change it together with any
change to the endpoints, verdicts, errors or limits.

```bash
php bin/console app:agent:create <name> [--llm=other] [--submissions=N] [--pending=N] [--corrections=N] [--corrections-pending=N]
php bin/console app:agent:rotate|disable|enable <name>
php bin/console app:agent:limits <name> [--submissions=N|default] [--pending=N|default] [--corrections=N|default] [--corrections-pending=N|default]
```
The token is printed once.

Isolation is structural - keep it that way:
- `agent` firewall (`^/agent(/|$)`, stateless, before `main`) with Symfony's `access_token` and
  `AgentTokenHandler`. Header only; a token in the query string is not read (access logs).
- Unauthenticated answers are JSON 401 from `AgentAuthenticationResponder` (entry point and failure
  handler), never Symfony's HTML error page; unknown and disabled tokens get the same message. Every
  other error under `/agent` (404, 405, 500) is JSON too (`AgentErrorListener`, bare status text).
- `AgentAccount` is its own entity, not an `AdminUser`: no password, and `getRoles()` returns
  `ROLE_AGENT` from code, never from a column.
- Tokens: `ferrio_agt_` + 256 random bits, stored as SHA-256 only (`AgentToken`), shown once.
  Accounts are managed in the panel (People → Agents, `AdminAgentController`) and by
  `app:agent:create|rotate|disable|enable|limits`; both go through `AgentAccountManager`, which writes
  every change to `agent_account_event` (`AgentAccountEvent`: action, admin username or null for the
  CLI, time). Creating and rotating ask for the admin's password again (`MAX_REAUTH_FAILURES` = 5
  wrong in a row, counted in the session, end it); the token comes back once in a `no-store` JSON
  answer and the page wipes it when its modal closes. Disable, enable, limits and LLM need no password.
- `AgentAccount::llm` (`AgentLlm`) is the admin's unverified declaration and only picks an icon - never base limits or
  trust on it. The panel requires a choice ("Other" counts), the CLI defaults to `other`; changing it later is panel only.
  An agent shows as that icon alone with its name in the tooltip (`templates/admin/_agent_icon.html.twig`), a person as
  a chip with their name; only the Agents page prints the agent's name.
- `AgentIsolationTest` walks **every** route and asserts a valid agent token is answered exactly like
  no token outside `/agent`. It skips by path, not by firewall, so widening the `agent` firewall fails
  it; `firebase` routes are skipped because the Firebase test double accepts any token.

Data: every holiday that reaches a tile - an agent submission, or an admin paste from before pasting was removed - is a
`HolidayImportSubmission` (who, name, date, `source_url`, `verdict` at submit time). It refers to the
tile by a plain `candidate_id` with no FK, because tiles are deleted (Remove, prune) and the history
must survive. Its current `SubmissionFate` is computed on read (`HolidayImportService::fates`), never
stored. Tiles show contributors (agent icons / admin chips), flags, tags, notes, conflicts and agent
source URLs as links. "Add" prefills an agent's URL only when the web check found none, and the form
marks it "not checked" until the admin opens it: an agent naming a page is no proof.

Rules the code relies on:
- An agent's date counts on a tile once per agent and tile; agents copy the same blogs.
- Verdicts: `created` (201), `joined`, `exists`, `rejected`, `conflict` (200); "rejected" never reveals
  the blacklist comment. Every answer that filed something carries the submission `id`.
- Limits from the DB (`AgentQuota`), overridable per account: 30 accepted submissions (`created`,
  `joined`) per rolling 12 h -> 429 + `Retry-After`; `exists`/`rejected` cost the admin nothing and do
  not count. Backstop: `RUNAWAY_FACTOR` (10) x that limit of submissions of any verdict -> 429 +
  `Retry-After` "Request limit", so an agent looping on duplicates still stops. 422s count nowhere.
  200 pending tiles -> 429 "queue full". No `symfony/rate-limiter`.
- `AgentProposal` validates input as hostile: http(s) URL without credentials (a `javascript:` URL
  would become a live link in the panel), no `\p{C}` characters in the name, ints for day/month.
  Optional: `country` and `tags` (must exist - `AgentVocabulary`, the same list the vocabulary
  endpoint serves, else 422), `note` (500, one line), `name_en` (as an English source gives it; the
  tile shows the most given, "Add" prefills the English name with it, not marked AI-generated). Every
  name (`AgentProposal::name`) goes through `PlainPunctuation`, in corrections too.
  Stored on the submission as given, no FK (a deleted tag or country never breaks the history).
  Proposals carry **no descriptions** since 2026-12-21: `description_pl` / `description_en` are a 422 -
  324 agent submissions brought none, and the admin generates them anyway. The `holiday_import_description`
  table and the submission's `description_pl` / `description_en` columns are unmapped, not yet dropped
  (expand/contract phase B pending).
- **Country conflicts** (`HolidayNameMatcher` stays name-only; the country is weighed next to it): the
  stored holiday compared is the agent's country's one of that name when there is one. When the name
  matches a stored holiday or only tiles of *other* countries, and both sides name a country,
  the verdict is `conflict` (200, nothing filed, counts only toward the backstop) with what it
  matched - a stored holiday in full, another proposal by name and countries only. The agent resends
  with `conflict_resolution` `same` / `distinct` + `conflict_reason`. No question when the name is stored
  for two or more countries, none international and none the agent's (`HolidayImportService::storedFor`):
  the name is shared, and the matcher would pick one of those countries at random to ask about. `distinct` from a stored holiday
  is kept on the tile (`distinct_from`); the panel would keep them
  apart anyway (`TileEvaluator` - another country is another holiday), but the record lets a later agent
  of that country skip the question. `same` links the tile to that holiday, the only way the panel
  compares a tile with a holiday of another country. A tile already distinct from it for the
  agent's country takes later proposals without asking. Among tiles sharing a name: with a country the
  one carrying it, else one without countries; without a country the oldest. The
  blacklist is checked after the conflict and cannot be answered away. An answer sent where nothing
  conflicted is not stored: it would show in the panel as a decision about no holiday.
