---
paths:
  - "tests/**"
  - "phpunit.dist.xml"
  - ".env.test"
---

## Testing

- Tests extend `WebTestCase` and use `Liip\TestFixturesBundle` with `DAMA\DoctrineTestBundle` for transactional test
  isolation.
- Fixtures live in `tests/Fixture/` and are loaded per-test in `setUp()`.
- `TestUtilTrait` provides `request()` and `getFixture()` helpers used across all controller tests.
- Test environment uses SQLite in-memory (configured in `.env.test`).
- Admin tests sign in with `$this->client->loginUser($admin)`; an unauthenticated `/admin/*` request is a 302 to
  `/`, not a 401 (details in `rules/admin-auth.md`).
- SQLite has no MySQL collations and its LIKE folds only ASCII case. A test of a query that relies on
  `COLLATE utf8mb4_0900_ai_ci` calls `MysqlCollationTrait::emulateMysqlCollation()` in `setUp()`; it overrides
  SQLite's `like()` on the shared (DAMA) connection, so the folding stays for the rest of the run.
