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

## December 30 follow-up and January 1 target

Target publication date: **January 1, 2027 (America/Toronto)**. The reviewed `main`
commit is `0c63ab577f3e453cff809cfe963fdee31b7a4296`, including the merged GPL metadata
correction. Its application code and dependency lock match the locally tested RC.

- The owner reports two weeks of successful production use. This is useful operational
  evidence, but the deployed SHA has not been verified and it does not establish that
  the newly updated dependencies have completed the same observation period.
- GitHub CI is blocked before test execution: both jobs request `ubuntu-latest` and
  have no assigned runner. Repository Actions and organization standard hosted runners
  are enabled. This matches GitHub's active
  [runner-assignment incident](https://www.githubstatus.com/incidents/7tc25rmr251l).
  The latest incident update checked was December 30 at 22:56 UTC. The
  [main run](https://github.com/OKayInc/bookings/actions/runs/52859752623) was cancelled
  and retried once; attempt 2 remains queued at this check. No passing CI result is
  claimed, and no runner-label or permissions change is justified by this evidence.
- A desktop smoke check of the live public booking flow passed: appointment selection,
  availability retrieval, temporary hold, questionnaire rendering, and recalculation
  from CAD 50 to CAD 75 when a CAD 25 extra was selected. No booking was submitted,
  payment made, or customer information entered. The temporary hold was left to expire.
  This does not verify mobile layout, authenticated workflows, or the deployed SHA.
- Deployment-host checks could not run because remote execution is unavailable.
  The owner confirmed there is no staging URL or alternate server-access route.
  The remaining host and provider checks below need owner-run evidence or restored access.

Before publication, record the exact tested/deployed commit and close the remaining
gates. Keep changes limited to release blockers. Once those gates pass, prepare a PR
changing `VERSION` to `1.0.0` and finalizing release notes, merge it, require green CI
on that final `main` commit, then publish the `1.0.0` tag and GitHub release on January 1.
Do not treat the date alone as approval to skip a failed or unverified gate.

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
- [x] Confirm GPL v3 licensing: `composer.json` declares `GPL-3.0-only`, matching
  the existing GPL v3 `LICENSE`, as confirmed by the owner.
- [x] Receive the owner's production observation report: two weeks of use with no
  problems reported. This covers the existing deployment, not an independently
  verified two-week soak of the updated RC dependencies.
- [ ] Smoke-test the final RC deployment and resolve any release-blocking regressions.

Use [INSTALL.md](INSTALL.md) for deployment and [TESTING.md](TESTING.md) to reproduce
automated checks. Record the deployed commit and the outcome of each remaining gate.
