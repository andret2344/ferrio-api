---
paths:
  - "src/Controller/Admin/AdminUserController.php"
  - "src/Service/AdminUserService.php"
  - "src/Service/BanService.php"
  - "src/Service/FirebaseUserLookup.php"
  - "src/Entity/Ban.php"
  - "src/Controller/v3/PollControllerV3.php"
  - "src/Controller/v3/UserControllerV3.php"
  - "src/Twig/AdminNavRuntime.php"
  - "templates/admin/users/**"
  - "templates/admin/stats/users.html.twig"
  - "templates/admin/components/ban_modal.html.twig"
  - "assets/users.ts"
  - "assets/reports.ts"
---

## Users & bans (Admin UI)

There is no local user table — an end user only exists as a Firebase UID repeated across the four report tables, the
poll votes and the `ban` table. `FirebaseUserLookup` resolves UIDs to name/email/avatar (Gravatar identicon fallback);
`AdminUserService` does the GROUP BY aggregation over the report tables and owns the bulk report deletion.

The two user-facing pages live in different places on purpose: the read-only **User stats** page is a Stats page
(`/admin/stats/users`, `AdminStatsController::users`, see above), while **Banned** (`/admin/bans`, route
`admin_users_banned`, `AdminUserController::banned`) is a top-level drawer entry — the `ban` table (user, reason,
report counts, ban date) with unban and, when the user still has reports, a "delete their reports" button. Its sidebar
badge is `AdminNavRuntime`'s `banned` count. `AdminUserController` also owns every `/admin/api/users/*` write endpoint.

Bans are **permanent**: `Ban` stores `user_id` (unique), `reason`, `datetime`; unbanning deletes the row and re-banning
overwrites the reason (`Ban::update`). `BanService::getBanInfo` is what blocks banned users from reporting
(`UserControllerV3`) and voting (`PollControllerV3`).

Every ban entry point opens the same modal, `admin/components/ban_modal.html.twig` (ban / unban / delete-reports),
driven by `assets/users.ts`: the reporter bar of both report moderation modals (a Ban button that flips to Unban with a
"Banned" badge carrying the reason), the reporter rows of the User stats table, and the "Ban user" topbar button on the
User stats and Banned pages (manual ban by UID). The ban modal always asks what to do with the user's reports: keep
them, delete only the pending
(`REPORTED`) ones, or delete all — with live counts fetched from `GET /admin/api/users/report-counts`. The JSON
endpoints (`/admin/api/users/ban`, `/unban`, `/reports/delete`) are CSRF-protected with the `user_ban` token and use
`snake_case` keys like every other admin API. Report rows carry the reporter's ban state as
`data-report-user-banned` / `data-report-user-ban-reason`; after a ban/unban `users.ts` reloads the Users pages and
emits `ferrio:user-updated` elsewhere, which `reports.ts` uses to patch the rows in place (or reload, if reports were
deleted).
