---
paths:
  - "config/packages/security.yaml"
  - "src/Controller/AgentProposalController.php"
  - "src/Controller/AdminImportController.php"
  - "src/Command/Agent/**"
  - "src/DTO/AgentProposal.php"
  - "src/Entity/AgentAccount.php"
  - "src/Entity/HolidayImportSubmission.php"
  - "src/Security/Agent*.php"
  - "src/EventListener/AgentErrorListener.php"
  - "docs/agent-instructions.md"
  - "src/Service/Agent/**"
  - "src/Service/Import/HolidayImportService.php"
  - "templates/admin/import/**"
  - "tests/Security/AgentIsolationTest.php"
---

# Agent proposals (`/agent/*`)

AI agents (the first is OpenAI's Dot) propose **fixed** holidays for the import page through
`POST /agent/proposals`; `GET /agent/proposals` lists the caller's own proposals. That is the whole
surface: no description, no edit (resubmitting appends), no read access to tiles or other agents.
`docs/agent-instructions.md` is the text the user pastes into an agent: change it together with any
change to the endpoints, verdicts, errors or limits.

Isolation is structural - keep it that way:
- `agent` firewall (`^/agent(/|$)`, stateless, before `main`) with Symfony's `access_token` and
  `AgentTokenHandler`. Header only; a token in the query string is not read (access logs).
- Unauthenticated answers are JSON 401 from `AgentAuthenticationResponder` (entry point and failure
  handler), never Symfony's HTML error page; unknown and disabled tokens get the same message. Every
  other error under `/agent` (404, 405, 500) is JSON too (`AgentErrorListener`, bare status text).
- `AgentAccount` is its own entity, not an `AdminUser`: no password, and `getRoles()` returns
  `ROLE_AGENT` from code, never from a column.
- Tokens: `ferrio_agt_` + 256 random bits, stored as SHA-256 only (`AgentToken`), shown once.
  Accounts are CLI-only: `app:agent:create|rotate|disable|enable|limits`.
- `AgentIsolationTest` walks **every** route and asserts a valid agent token is answered exactly like
  no token outside `/agent`. It skips by path, not by firewall, so widening the `agent` firewall fails
  it; `firebase` routes are skipped because the Firebase test double accepts any token.

Data: every holiday that reaches a tile - agent submission or admin paste - is a
`HolidayImportSubmission` (who, name, date, `source_url`, `verdict` at submit time). It refers to the
tile by a plain `candidate_id` with no FK, because tiles are deleted (Remove, prune) and the history
must survive. Its current `SubmissionFate` is computed on read (`HolidayImportService::fates`), never
stored. Tiles show contributors (agent / admin chips) and agent source URLs as links - never
prefilled into "Add": an agent naming a page is no proof.

Rules the code relies on:
- An agent's date counts on a tile once per agent and tile; agents copy the same blogs.
- Verdicts: `created` (201), `joined`, `exists`, `rejected` (200); "rejected" never reveals the
  blacklist comment.
- Limits from the DB (`AgentQuota`), overridable per account: 30 accepted submissions (`created`,
  `joined`) per rolling 12 h -> 429 + `Retry-After`; `exists`/`rejected` cost the admin nothing and do
  not count. Backstop: `RUNAWAY_FACTOR` (10) x that limit of submissions of any verdict -> 429 +
  `Retry-After` "Request limit", so an agent looping on duplicates still stops. 422s count nowhere.
  200 pending tiles -> 429 "queue full". No `symfony/rate-limiter`.
- `AgentProposal` validates input as hostile: http(s) URL without credentials (a `javascript:` URL
  would become a live link in the panel), no `\p{C}` characters in the name, ints for day/month.
