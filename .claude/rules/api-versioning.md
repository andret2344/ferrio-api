---
paths:
  - "src/Controller/v2/**"
  - "src/Controller/v3/**"
  - "tests/Contract/**"
  - "tests/Controller/v2/**"
  - "tests/Controller/v3/**"
  - "config/packages/security.yaml"
---

## API Versioning

Controllers are organized in `src/Controller/v2/` and `src/Controller/v3/` with route prefixes `/v2/` and `/v3/`.
(v1 no longer exists — no client queries it.) v2 routes use path parameters with inline regex constraints (e.g.,
`{language<^\S{2}$>}`); v3 uses query parameters exclusively.

Version numbers are a snapshot of the *whole* API, not per-resource. The rule for a resource whose behavior is
identical across a version range: mount ONE controller under a version-parameter prefix so a single definition serves
all those versions —
`#[Route('/{_version<v2|v3>}/report', name: 'report_')]`. Releasing a new version then costs no new code for
unchanged resources — you widen the `_version` regex. When a resource's behavior actually changes in a new version,
split it into a separate versioned controller instead (freeze the old one's regex, add a new one). Back-compat holds
because old prefixes are never unmounted. `report` is the current example (served at `/v2/report` and `/v3/report`
by the same `ReportControllerV2`); v3 also has its own distinct report contract at `/v3/users/reports`
(`UserControllerV3`). `countries` and `missing` are deliberately v2-only. Security `access_control`
paths must match the same range — use `^/v\d+/report` (version-agnostic) for aliased resources, a pinned `^/v2/...`
for single-version ones.

Contract tests (`tests/Contract/`) unify the driver but freeze the data. The v2 report/suggestion matrix
({error, suggestion} × {fixed, floating}) is driven by a single `V2/ReportsContractTest` with a data-provider over
combos; v3 does the same in `V3/UserReportsContractTest`. Frozen request/schema fixtures under `data/**` stay
per-combo and append-only — unify test code, never the fixtures. For a resource aliased across versions (report),
the provider adds a **version axis**: the same frozen generation is replayed against every version path that serves
it (`/v2/report` and `/v3/report`), which catches an alias silently drifting the response shape. "Always latest" is
covered by the ordinary controller tests, never the frozen contract suite.
