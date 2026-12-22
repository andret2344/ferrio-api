---
paths:
  - "tests/**"
  - "phpunit.dist.xml"
  - ".env.test"
---

## Testing

PHP tests below; the frontend's Vitest tests (`tests/assets/`, `yarn test`) are in `rules/typescript.md`.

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
- `phpunit.dist.xml` pins `memory_limit` to 128M, so CI (always a cold cache) has the local budget. A cold
  `var/cache/test` costs ~30 MB more than a warm one: measure memory after `rm -rf var/cache/test`. A test that
  calls `disableReboot()` and sends many requests runs `gc_collect_cycles()` after each, as `AgentIsolationTest`
  does - the reboot it turned off is what normally collects them.
