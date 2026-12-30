# Appointment To 1.0.0-rc.1

Prepared on 2026-12-30 from `main` commit
`c324deed74359bfb2284e12ca2adde87b41a703e`.

This is a release candidate for review and stabilization, not a declaration that the
production acceptance period has completed. Merge the reviewed PR before tagging
`1.0.0-rc.1` on the approved commit. No production deployment is part of this change.

## Changes

- Restore payment collection/retainer settings when selected equipment is paid even
  if the appointment's base pricing is free. The UI now agrees with server validation.
- Refresh JavaScript fixtures for responsible-user fields, initial checkout quotes,
  and the current ticket configuration script. Preserve all existing assertions and
  add a free-equipment regression case.
- Run the test database safeguard before Laravel's destructive database test traits;
  add regression tests for unsafe database names, wrong drivers, and valid test databases.
- Update vulnerable dependencies within the existing Composer constraints. The initial
  audit reported 95 advisories across 15 packages; the updated lock has no reported
  advisories or abandoned packages. This is dependency-audit evidence, not a comprehensive
  application security certification.
- Add automated PHP/MariaDB/Redis and JavaScript checks for PRs and `main`.
- Add `VERSION` and replace outdated installation/verification guidance with current
  release, deployment, and testing instructions.

No database migrations are added by this PR. Install from the committed lock file;
do not run an unbounded `composer update` on production.

## Verification

Environment: PHP 8.4.27, MariaDB 11.8.9, Redis 8.0.2, Node.js 24.24.0, GD with WebP.
The new CI workflow targets PHP 8.4, MariaDB 10.11, Redis 7, and Node.js 22.

| Check | Result |
| --- | --- |
| Complete PHP suite, `RUN_REDIS_TESTS=1`, fail on warnings/risky tests | 905 passed; 5,877 assertions; no skips reported |
| JavaScript suite | 85 passed; no skips |
| Real Redis queue test | Passed: after-commit dispatch, coalescing, rollback, processing |
| Concurrent staffing acceptance tests | Passed using separate processes and MariaDB |
| Composer validation | Passed with `--strict` |
| Composer locked dependency audit | No advisories or abandoned packages |
| Production dependency installation | `composer install --no-dev` and package discovery passed in a separate checkout |
| Configuration, routes, Blade caches | Built successfully, including without development dependencies |
| Fresh schema | All 102 migrations applied to a disposable MariaDB database |
| Rendered desktop/mobile browser smoke | Blocked: Chromium cannot create its required Unix socket in this execution environment; staging review remains required |
| Repeat migration | No outstanding migrations |
| Database backup/restore rehearsal | Restored all 102 migration records and synthetic user/appointment-type fixtures into a separate database |

The backup rehearsal used synthetic data. It does not establish that the actual
production backups, uploaded files, or encryption key are recoverable. Provider HTTP
responses and mail delivery are mocked in the automated suite, except for the actual
local Redis/MariaDB behavior noted above.

## Required before promoting to 1.0.0 stable

- [ ] Confirm the PR's GitHub Actions run passes on MariaDB 10.11 (local tests used 11.8).
- [ ] Verify desktop and mobile booking, resource confirmation, and payment review on staging.
- [ ] Verify Google and Microsoft OAuth connection/refresh, conflict detection, and event
  location/create/update/cancellation against real test calendars. Confirm Google verification status.
- [ ] Verify Stripe/PayPal sandbox payments, duplicate callbacks, refunds, and subscriptions;
  verify offline receipts and tips with the deployed build.
- [ ] Verify actual customer confirmation/reminder email delivery, including the initial
  payment reminder after required resources confirm.
- [ ] Verify an outgoing webhook reaches a controlled receiver and retries after failure.
- [ ] Rehearse restoration of the actual production database, uploaded files, and preserved
  `.env`/`APP_KEY` in isolation; verify representative existing bookings and encrypted settings.
- [ ] Confirm scheduler, all queue names, failed-job monitoring, and OPcache/worker restarts
  on the deployment host.
- [ ] Resolve the existing license mismatch: `LICENSE` contains GPL v3 while
  `composer.json` declares MIT. License choice requires the owner's decision.
- [ ] Complete 1–2 weeks of fixes-only observation with no unresolved booking conflicts,
  incorrect charges, missing confirmations, or tenant-access problems.

Use [INSTALL.md](INSTALL.md) for deployment and [TESTING.md](TESTING.md) to reproduce
automated checks. Record the deployed commit and the outcome of each remaining gate.
