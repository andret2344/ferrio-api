---
paths:
  - "src/Controller/v2/ReportControllerV2.php"
  - "src/Controller/v3/UserControllerV3.php"
  - "src/Handler/**"
  - "src/DTO/*Report*.php"
  - "src/DTO/*Suggestion*.php"
  - "src/DTO/DeviceDTO.php"
  - "src/Entity/*Suggestion.php"
  - "src/Entity/*Error.php"
  - "src/Entity/ReporterDeviceMetaTrait.php"
  - "src/Entity/Country.php"
  - "config/services.yaml"
---

## User Reports (Suggestions & Errors)

`UserControllerV2` dispatches to handler classes via `ReportHandlerInterface`. Four handlers cover the matrix of
{suggestion, error} × {fixed, floating}. Handlers are wired explicitly in `config/services.yaml`.

Reports carry two distinct country fields, and only one is a reference. A suggestion's `country` is a real FK into
`country` — the user picks it from the list `GET /v2/countries` serves. `device_country` (in `ReporterDeviceMetaTrait`,
on all four report tables) is **telemetry**: a plain `VARCHAR(2)` holding whatever ISO-3166 code the reporter's device
locale reported. It has no FK, because a device may legitimately sit in a country we hold no holidays for, and an FK
would silently null those rows out and skew `by_device_country` in `/admin/api/reports/stats`. Normalization
(uppercase, `''`/`'null'` → `null`) is the pure static `Country::normalizeCode`. Do not "fix" this into a relation.

A report of a holiday that no longer exists (a client's stale cache) gets a 404 with `{"error": "holiday_not_found"}` from
`/v3/users/reports`; the Android app matches on that code and refreshes its calendar. The same handlers serve
`/v2/report` and `/v3/report`, which keep their original 400 - hence `HolidayNotFoundException` extends
`BadRequestHttpException` and only `UserControllerV3` catches it.
