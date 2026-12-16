---
paths:
  - "src/Controller/AdminController.php"
  - "src/Controller/AdminApiController.php"
  - "src/Controller/AdminTagController.php"
  - "src/Controller/AdminLanguageController.php"
  - "src/Twig/**"
  - "templates/admin/**"
  - "templates/components/**"
  - "assets/reports.ts"
  - "assets/languages.ts"
  - "assets/sidebar.ts"
---

## Admin UI

`AdminController` + `WebController` serve Twig templates under `/admin`. Protected by `ROLE_ADMIN`, see
"Admin authentication" below.
`AdminTagController` (under `/admin/tags`) handles tag (category) management with chip UI and per-type usage counters.
`AdminLanguageController` (under `/admin/languages`) handles language create/delete; deletion requires the user to
type either the language's display name or the literal word `DELETE` in a confirmation modal, and cascades all
related rows (fixed/floating holiday translations, error reports, category translations) in a single transaction.
The Polish source language (`pl`) cannot be deleted from the UI.

Reports moderation is split into four separate drawer entries under a "Reports" sidebar group — one page per report
type at `/admin/reports/{type}` where `type` ∈ `fixed-suggestions | floating-suggestions | fixed-errors |
floating-errors` (route `admin_reports`). `/admin/reports` (route `admin_reports_index`) 302-redirects to the first
type. Each page renders a single `admin/components/reports_table.html.twig` (no tabs) plus the matching moderation
modal (suggestion modal for `*-suggestions`, error modal for `*-errors`). Per-type pending badges in the sidebar come
from `AdminNavRuntime`'s `reportsByKind` (the `reported`-state count per `ReportKind`). The dashboard's Reports panel
rows link to the corresponding per-type page. `admin_reports_moderate` / `admin_reports_delete` remain the shared
POST endpoints driven by `assets/reports.ts`.
