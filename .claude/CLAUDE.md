# Ferrio API

## Project Overview

Ferrio API is a Symfony 8.2 / PHP 8.6 application that serves holiday data (fixed and floating) across multiple
languages and countries. It exposes a versioned JSON REST API (v2, v3) and includes a Twig-based admin UI (`/admin`)
protected by a form login. The legacy `/manage` prefix is gone entirely - those URLs 404.

## Commands

```bash
# Install dependencies
composer install
yarn install

# Run all tests (uses SQLite in-memory, no DB setup needed)
vendor/bin/phpunit

# Run a single test class
vendor/bin/phpunit tests/Controller/v2/CountryControllerV2Test.php

# Run a single test method
vendor/bin/phpunit --filter testGet tests/Controller/v2/CountryControllerV2Test.php

# Frontend tests (Vitest + jsdom, tests/assets/)
yarn test

# Build frontend assets
yarn build        # production
yarn dev          # development
yarn watch        # development with watch

# Local database: MySQL in Docker on 127.0.0.1:3306 (compose.yaml), the same version as production's
# stack (docker/compose.prod.yaml).
# Every project's dev database uses host port 3306 - stop the others first.
docker compose -f compose.yaml up -d

# Doctrine migrations
php bin/console doctrine:migrations:migrate

# Create an admin panel account (interactive; the only way to provision one)
php bin/console app:user:create

# Change an existing admin's password (identifier = e-mail or username)
php bin/console app:user:password [user]

# AI agent accounts (options in rules/agent-proposals.md; also in the panel under People → Agents)
php bin/console app:agent:create|rotate|disable|enable|limits <name>

# Clear cache
php bin/console cache:clear
```

## Domain Model

Two holiday types with parallel structures:

- **Fixed holidays** — tied to a specific month/day (e.g., Christmas). Entities: `FixedHoliday`, `FixedHolidayMetadata`,
  `FixedHolidaySuggestion`, `FixedHolidayError`
- **Floating holidays** — date varies per year. In v2, computed by a `Script` entity using `args` (JSON array for JS
  scripts). In v3, computed by `AlgorithmResolver` using `algorithmArgs` (JSON object with named keys). Entities:
  `FloatingHoliday`, `FloatingHolidayMetadata`, `FloatingHolidaySuggestion`, `FloatingHolidayError`

Holidays are keyed by a composite ID of `Language` + `Metadata`. Each holiday entity implements `JsonSerializable` for
API output.

`FloatingHolidayMetadata` has two args columns:

- `args` — JSON array for v2 script-based calculation (e.g., `[2026, 4]`)
- `algorithmArgs` — JSON object for v3 algorithm-based calculation (e.g., `{"2026": "15.4"}`)

## Invariants

Breaking one of these is a bug, whatever the tests say:

- A version number is a snapshot of the whole API and an old prefix is never unmounted. Shipping a new version
  means widening the `_version` regexes, the `^/v\d+/...` access rules **and** `ApiHitCounter::VERSIONS`
  (`rules/api-versioning.md`, `rules/admin-stats.md`).
- Migrations are additive: the old release runs on the new schema during a deploy and a rollback never undoes one.
  Destructive changes go expand/contract, one table per migration (`rules/deploy.md`).
- The image is built `--no-dev`: anything production code uses belongs in `require`, and env-specific
  `config/packages/` files need a `when@<env>` guard (`rules/deploy.md`).
- An agent token opens nothing outside `/agent`; `AgentIsolationTest` guards it (`rules/agent-proposals.md`).
- AI output is never applied on its own: generated date notes, found source URLs, agent proposals and agent
  corrections are shown to the admin, who decides (`rules/holiday-detail.md`, `rules/holiday-import.md`,
  `rules/agent-corrections.md`).

## Single authorities

- `HolidayNameMatcher` - every "is this the same holiday?" check; never compare holiday names as exact text.
- `HolidayKind` - fixed or floating and the entity classes of each; never switch classes on a `'fixed'` string.
  DTOs and stored columns keep the plain value.
- `JsonBody::of` - a request's JSON body; each endpoint keeps its own error shape for a bad one.
- `Algorithm` enum + `AlgorithmResolver` - floating-holiday dates in v3; each case has a resolver and a `label()`.
- `ApiHitCounter::isCountable` - what counts as API traffic.
- `Country::normalizeCode` - ISO country code normalization.
- `HolidayImportService` - import tiles; `TileEvaluator` - a tile's status (name, country, date); `AgentQuota` - agent limits;
  `AgentAccountManager` - every change to an agent account, with its history.
- `CorrectionService` - every agent correction and its accept/reject; `HolidayRemover` - deleting a holiday.
- `FirebaseUserLookup` - Firebase UID to name/e-mail/avatar; `BanService::getBanInfo` - who may report and vote.
- `AdminNavRuntime::counts` - sidebar badge counts; `assets/sidebarCounts.ts` - refreshing them without a reload.
- `PlainPunctuation` - the quotes, dashes and ellipsis of every name and description that comes from AI (generator,
  agent proposals and corrections); enforced in code, not in the prompts. What the admin types is left alone.
- `FactFinder` + `FetchedPages` - what a generated description may state: only facts whose quote stands on a page the model
  opened. `DescriptionWriter` writes from them, `AnthropicMessages` makes every call to Anthropic.
- `GeneratedTextGuard` - whether an answer of the generator is a holiday text at all, and not a refusal, working notes or
  words with letters of another alphabet.

## Key Conventions

- PHP 8.5 property hooks and `private(set)` visibility are used in entities.
- Prefer the PHP 8.5 pipe operator to nested calls (`array_filter(...) |> array_values(...)`), and keep a function's
  cognitive complexity at 15 or less (the IDE's Sonar check) - split it into named steps rather than suppress it.
- Doctrine mapping uses PHP 8 attributes (not XML/YAML).
- Controllers sit by who calls them, as the firewalls split them: `Controller/Admin/` (the panel, `/admin`), `Controller/Agent/`
  (`/agent`, token), `Controller/v2|v3/` (public API); tests mirror it. Class names keep their `Admin`/`Agent` prefix.
- Avoid ternary expressions (`?:`) in PHP — prefer `if`/`else` blocks for clarity. Simple one-liners (a single condition
  assigning or returning, fits cleanly on one line) are the allowed exception, as
  are Twig inline ternaries inside template attributes where `{% if %}` would be unwieldy. Avoid nested
  or multi-condition ternaries even when they fit on a line.
- All JSON keys in admin internal APIs (`/admin/api/*`) and JSON embedded in Twig templates (data-* blobs and
  `<script type='application/json'>` payloads) MUST use `snake_case` — never camelCase. The PHP-side variable that
  holds the value can stay camelCase; only the JSON key gets converted (e.g. `'country_code' => $country->isoCode`).
  This convention does NOT apply to public versioned APIs under `/v2`, `/v3` — those keep their existing shape
  for backwards compatibility.
- LF line endings in every file, each ending with a final newline - `.gitattributes`
  (`* text=auto eol=lf`) and `.editorconfig` enforce it. CRLF only for `*.bat` / `*.cmd`. Never convert a file
  to CRLF. The repo used CRLF until 2026-11 and that broke production twice: CI checked files out with CRLF,
  and a shebang ending in `\r` (`#!/usr/bin/env php\r` in `bin/console`) cannot run on Linux.
- In titles and headings, only use the plain ASCII hyphen `-` (the key on a normal keyboard). Never use en-dash `–`
  or em-dash `—`.
- Frontend uses Webpack Encore with TypeScript and Bootstrap 5 / MDB UI Kit. Icons: Bootstrap Icons, Unicons, Font
  Awesome 5.
- TypeScript conventions (single quotes, template literals, braces, named functions, `dataset`, `readonly`
  interface properties, components with state and `render()`, Vitest) are in `rules/typescript.md`.
- CI runs on GitHub Actions (`.github/workflows/ci.yml`): PHPUnit on PHP 8.6, Vitest (`frontend`), the contract-fixture and
  destructive-migration checks, and - on a push to `main` only - the image build (see `rules/deploy.md`).
- Composer is at `C:\Tools\php86-nts\composer.bat` (not on PATH in bash).

## Commits

Commit finished, verified work on your own, without asking - one commit per topic, so the history reads and
reverts piece by piece. When the work is done, push the working branch and open a pull request to `main` (or add to
the one already open), also without asking, and say afterwards what is in it. Never push to `main` and never merge.
No signatures: no `Co-Authored-By`, session link or "Generated with" line in commits and pull requests.

## Where the rest lives

Rules in `.claude/rules/` load when their files are touched:

- `api-versioning.md` - version prefixes, aliased resources, contract tests.
- `api-v3.md` - the `/v3/holidays` endpoint.
- `algorithms.md` - floating-holiday algorithms and their args.
- `admin-stats.md` - API traffic metrics and the Stats pages and charts.
- `user-reports.md` - suggestions and error reports, `device_country`.
- `admin-auth.md` - admin login, accounts, password commands.
- `admin-ui.md` - admin pages, tags, languages, reports moderation.
- `admin-search.md` - holiday search page and the Ctrl+K palette.
- `users-bans.md` - end users, bans, the ban modal.
- `holiday-detail.md` - holiday list and detail pages, AI generation, Source URL.
- `holiday-import.md` - the name matcher and the import page.
- `agent-proposals.md` - `/agent/*`, agent accounts and limits.
- `agent-corrections.md` - agent corrections of stored holidays and Inbox → Corrections.
- `deploy.md` - Docker deploy and what it requires of code.
- `testing.md` - test base classes, fixtures, the SQLite test database.
- `typescript.md` - TypeScript conventions for `assets/`, components, custom elements, Vitest.

## Keeping this file current

When you notice that this file or anything under `.claude/` is out of date (a command that
no longer works, a moved file, a new module, a changed convention), update it in the same
session and mention the change. Put new knowledge where it loads only when needed: about one
part of the code, in a file in `.claude/rules/` whose `paths:` cover that part; about a
procedure such as deploying, in a skill under `.claude/skills/`; here, only what applies to
every change. Keep it lean: only facts that would otherwise cost rediscovery.
