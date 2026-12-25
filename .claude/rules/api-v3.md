---
paths:
  - "src/Controller/v3/HolidayControllerV3.php"
  - "src/Service/HolidayServiceV3.php"
  - "tests/Controller/v3/**"
  - "tests/Contract/V3/**"
---

## v3 API

Single endpoint: `GET /v3/holidays` with query parameters:

- `lang` (required, case-insensitive) — language code
- `year` (optional, defaults to current year)
- `day` (optional) — filter by day of month
- `month` (optional) — filter by month
- `country` (optional, case-insensitive) — filter by country ISO code
- `grouping` (optional, default `false`) — when `true`, groups holidays by day in v2-compatible `HolidayDay` format
- `includeMatureContent` (optional, default `false`) — when `true`, includes holidays whose metadata `matureContent` is
  true alongside the rest; otherwise mature ones are filtered out

The v3 merges fixed and floating holidays into a unified flat list sorted by date. Each item has a prefixed `id` (
`fixed-*` or `floating-*`) and includes a `tags` array of tag names translated into the requested `lang` (falling
back to the tag slug when no translation exists). `categories` is a deprecated copy of `tags`: it stays in v3 for good
(the frozen contract requires it, the Discord bot reads it) and new clients read `tags`. Tags are bulk-loaded
once per side via DQL to avoid N+1.
