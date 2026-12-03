## What and why

<!-- What does this change, and what problem does it solve? Link the issue. -->

## How to test

<!-- Steps a reviewer can follow, e.g. "make install, open /projects/web/, drag WEB-3 to Done". -->

## Checklist

- [ ] `make check` passes locally (lint, static analysis, unit + integration tests, JS lint)
- [ ] `make e2e` passes if the change touches the front end
- [ ] New behaviour has tests
- [ ] Database changes are a **new** migration, and backwards compatible with the previous release (rollbacks don't undo migrations)
- [ ] User input is validated/sanitised, output escaped, and capability + nonce checks are in place
- [ ] Strings are translatable (`__()`, `esc_html__()`…)
- [ ] CHANGELOG.md updated if users or operators will notice
