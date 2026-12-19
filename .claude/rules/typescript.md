---
paths:
  - "assets/**/*.ts"
  - "tsconfig.json"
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
