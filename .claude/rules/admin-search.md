---
paths:
  - "src/Service/HolidaySearch.php"
  - "src/Controller/Admin/AdminSearchController.php"
  - "src/DTO/HolidaySearchResult.php"
  - "templates/admin/search.html.twig"
  - "templates/components/topbar.html.twig"
  - "assets/search.ts"
  - "tests/Controller/Admin/AdminSearchControllerTest.php"
  - "tests/Trait/MysqlCollationTrait.php"
---

## Holiday search (Admin UI)

`HolidaySearch` serves two callers that must always agree: the Search page (`/admin/search`, `admin_search`, Content →
Search, GET filters kind / country / tag / mature so a URL can be shared) and the palette's JSON
(`/admin/api/search`, `admin_api_search`, snake_case keys) behind the topbar button and Ctrl+K (`assets/search.ts`).

- A fragment of a name or description in any language; digits also look up the id. Fixed and floating ids are
  separate sequences, so an id can return one holiday of each kind. Ranking: id, Polish name, another language's name,
  a description - the non-Polish matches carry `match_language`, `match_field` and a snippet saying why the row is there.
- Comparison is `COLLATE utf8mb4_0900_ai_ci ... LIKE`, in native SQL (DQL has no COLLATE). The columns' own
  `utf8mb4_unicode_ci` folds case and accents but **not "ł"**, so "lodz" would miss "Łódź"; do not drop the COLLATE.
  User input is escaped for `%` / `_` with `ESCAPE '!'`.
- It is a lookup, not an identity check: `HolidayNameMatcher` stays the authority on "is this the same holiday?" and
  is not used here (it also runs in PHP, over every name).
- The palette builds results with DOM nodes and `textContent` only - names and descriptions come from agents and AI.
- Tests run on SQLite, which knows neither the collation nor accent folding: `MysqlCollationTrait` registers the
  collation name and overrides SQLite's `like()` to fold like MySQL (see `rules/testing.md`).
