---
paths:
  - "src/Controller/Admin/AdminController.php"
  - "src/Controller/Admin/AdminReportController.php"
  - "src/Controller/Admin/AdminApiController.php"
  - "src/Controller/Admin/AdminTagController.php"
  - "src/Controller/Admin/AdminLanguageController.php"
  - "src/Twig/**"
  - "templates/admin/**"
  - "templates/components/**"
  - "assets/reports.ts"
  - "assets/languages.ts"
  - "assets/sidebar.ts"
  - "assets/sidebarCounts.ts"
  - "src/Controller/Admin/AdminNavController.php"
---

## Admin UI

`AdminController` + `WebController` serve Twig templates under `/admin`. Protected by `ROLE_ADMIN`, see
"Admin authentication" below.
`AdminTagController` (under `/admin/tags`) handles tag (category) management with chip UI and per-type usage counters.
`AdminLanguageController` (under `/admin/languages`) handles language create/delete; deletion requires the user to
type either the language's display name or the literal word `DELETE` in a confirmation modal, and cascades all
related rows (fixed/floating holiday translations, error reports, category translations) in a single transaction.
The Polish source language (`pl`) cannot be deleted from the UI.

The sidebar (`templates/components/sidebar.html.twig`) has four collapsible groups, each answering one question:
**Content** (Fixed, Floating, Tags, Languages, Polls, Search - what is stored), **Inbox** (New holidays = the import
page, Corrections, the four user report pages, Blacklist - what waits for a decision), **Stats** (API, Holidays, Users, Agents -
how it is doing), **People** (Agents, Banned users - who has access). A group holding the current page always starts
open (`assets/sidebar.ts`), so every admin route must be in exactly one of the template's `*Active` lists - a new page that is in none opens with its group
collapsed. Holiday detail and new pages count as Fixed or Floating by their `kind`.

Sidebar counts are live: `GET /admin/api/nav-counts` answers all of them and `assets/sidebarCounts.ts`, the only code that
writes them, asks on load, on return to the tab and on `notifyCountsChanged()`. A script that changes data without a
reload calls that after success and never counts itself. A new count is a key in `AdminNavRuntime::counts()` plus the
`badge` and `title` macros in the sidebar template. `new_holidays` comes only from the endpoint (hidden until then):
it matches every tile against every stored name, too slow for each render.

Moments are shown in the admin's time zone, not the server's UTC: render them with Twig's
`local_time(at, 'datetime'|'date'|'relative', title_prefix, class)` (`LocalTimeExtension`), which emits a
`<local-time datetime format title-prefix>` custom element (`assets/localTime.ts`) that renders itself, also in
fragments inserted later, with no wiring; `format='title'` by hand keeps the text and only sets the hover title.
Never `|date()` for display. Form inputs work the same way: a `datetime-local` marked `data-utc-input` (poll start/end) is
shown in the browser's zone and sent back as UTC.

Reports moderation (`AdminReportController`) is split into four separate entries in the Inbox group — one page per report
type at `/admin/reports/{type}` where `type` ∈ `fixed-suggestions | floating-suggestions | fixed-errors |
floating-errors` (route `admin_reports`). `/admin/reports` (route `admin_reports_index`) 302-redirects to the first
type. Each page renders a single `admin/components/reports_table.html.twig` (no tabs) plus the matching moderation
modal (suggestion modal for `*-suggestions`, error modal for `*-errors`). Per-type pending badges in the sidebar come
from `AdminNavRuntime::counts()` (the `reported`-state count per `ReportKind`). The dashboard's Reports panel
rows link to the corresponding per-type page. `admin_reports_moderate` / `admin_reports_delete` remain the shared
POST endpoints driven by `assets/reports.ts`, which only starts `assets/reports/ReportsPage.ts`: `ReportsTable` (rows,
summary counts, sorting; rows reorder only on a header click), `ReportRow` (a row's data attributes are its state and
are updated after a decision or a ban), one `ModerationModal` per page with `ReporterCard` and a `SuggestionContent` or
`ErrorContent`, and `DeleteConfirm`. Formatting without DOM is in `reports/format.ts`.

Colours: the panel has one, dark theme, declared in `base.html.twig` (`data-bs-theme='dark'`) with Bootstrap's variables
set at the top of `assets/styles/app.scss`. Never rely on the browser's forced dark mode to judge a page: turn it off.
Text needs a contrast of 4.5:1 on `#16163a` - greys no darker than `#8484a6`, indigo no darker than `#7c7cd0`. A modal
may stand outside `.section-manage-main`; styles of shared controls therefore live in the `.section-manage-main, .modal`
block.
