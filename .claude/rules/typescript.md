---
paths:
  - "assets/**/*.ts"
  - "tsconfig.json"
  - "tests/assets/**"
  - "vitest.config.mts"
---

## TypeScript conventions

- Always use single-quoted string literals (no double quotes, no backticks unless interpolation is needed).
- Always use template-literal interpolation (`` `${a} ${b}` ``) over string concatenation with `+`.
- Always use curly braces for one-line `if`/`else`/`for`/`while` bodies — never the brace-less form.
- Prefer named `function` declarations over `const` arrow functions for top-level/module functions. Arrow functions
  are fine when passed as an argument (callbacks, handlers, array methods).
- Prefer `element.dataset.foo` over `element.getAttribute('data-foo')` when reading `data-*` attributes.
- Mark all interface properties `readonly` by default. Interfaces describe shapes that are passed around, not
  mutable state — if a property genuinely needs to be reassigned, model the mutability on a class instead.

## Components

A page script with more than a handful of interacting fields is split into component classes, as
`assets/holidayDetail/` and `assets/reports/` are; the entry file only builds the page component. Each component owns a part of the DOM, keeps its state in private fields and
derives that DOM from the state in one `render()`; it tells its parent about a change through an `onChange`
callback, and the parent re-renders whatever depends on more than one component. Nobody else writes to a
component's DOM - a component changes only elements it owns or is handed in its constructor (`GenerateButton`
is lent the field it fills). The reason: two places setting the same `disabled` is how the AI button got
unlocked mid-request. Pure logic (no DOM) stays in plain functions, as `textDiff.ts` does.

A widget that appears in fragments the server swaps in later is a custom element instead, so it needs no
wiring: `<local-time>` (`assets/localTime.ts`) is the first. Light DOM only, no Shadow DOM - the page's
Bootstrap styles must reach it.

## Tests

Vitest with jsdom, `yarn test`; files in `tests/assets/*.test.ts`. A page test mounts the template's markup
from a fixture (`tests/assets/holidayDetailFixture.ts`, `reportsFixture.ts`; `HolidayDetailFixtureContractTest` and
`ReportsFixtureContractTest` fail when one of its ids or `data-role`s is missing from the page the server renders),
mocks `axios` or `fetch`, `bootstrap` and `toast` (a mocked modal's `hide()` fires `hidden.bs.modal` later, as Bootstrap's does), and drives the page through DOM events. A script that registers a
`DOMContentLoaded` listener is started by catching that listener (see `open()` in `holidayDetail.test.ts`):
dispatching the event would also wake every copy imported by earlier tests. CI runs it as the `frontend` job,
which the image build needs.
