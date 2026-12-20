# On-demand replacement-group staffing

Implemented against `OKayInc/bookings` main commit
`482c914a64ec607bc8c24a462913ec4710e2a0d5` (the booking restoration / overdue-payment update).

## What this adds

An organization keeps reusable groups of people resources independently of appointment-type resource assignments. An appointment type may select a group, a minimum required number of accepted people, a desired number, and its initial candidates. The business can invite other members of the same group for a particular appointment, even if those people are not assigned to its type.

Each group defaults to **manual invitations**. Selecting **automatic invitations** lets the scheduler invite eligible members by priority when positions remain unfilled. Managers retain a manual invitation action and can pause automatic escalation for an individual appointment.

This release covers staffing for Appointment To appointments, including appointments representing work that needs on-call people. A separate restaurant rota or standalone shift-management module is not part of this change.

## Compatibility with production appointments

- The migration creates six new tables and adds the nullable `appointments.staffing_snapshotted_at_utc` marker. It does not update booking status, prices, payments, existing resource pivots, or confirmation responses.
- It does not infer groups from existing replacement-group names, migrate existing appointments, or send invitations during deployment.
- An appointment type with no staffing rules uses its existing required, optional, and replacement-resource behavior.
- Creating or changing a type's staffing rules affects **new appointment sessions only**. An additional customer joining an existing session uses that session's existing staffing, including a legacy session created before deployment.
- New sessions snapshot their group name, minimum, desired count, invitation mode, response window, cutoff, and automatic invitation cap. Later type or group-default edits do not rewrite those snapshots. Current group membership, resource activity, and organization access are checked when making new offers and accepting them.
- Existing optional and required confirmations are not converted. In particular, a legacy required replacement group still has its current decline behavior until it is explicitly mapped into on-demand staffing for new sessions.
- New staffing requests do not change booked prices, retainers, deposits, or payment snapshots.
- No Composer dependencies or frontend assets are changed.

### Explicit use on an existing appointment

The booking page has **Manage on-demand staffing**. A manager can explicitly add a group to that one appointment. This does not alter its appointment type or reinterpret the old resource confirmations.

For an existing photo appointment needing an extra helper, add Help with **minimum 0 / desired 1**, then invite Help3. Historical optional declines retain their legacy meaning and allocations; this one-off request does not silently rewrite them. A minimum above zero explicitly adds a new confirmation requirement to every active booking in that appointment session.

## Configure the Help1 / Help2 / Help3 example

1. Under **Resources**, ensure Help1, Help2, and Help3 are active person resources with linked people and contact email addresses. Existing shared people resources are supported; sharing must remain valid and their availability must be configured for the receiving organization.
2. Open **Resources → Resource groups → Add group**. Create **Help**, and include all three people.
3. Keep **Manual** for owner-selected invitations, or select **Automatic**. For automatic mode, set member priorities and mark the people eligible for automatic invitations. Smaller priority numbers are considered first; ties use resource ID order.
4. Edit the photo appointment type. Keep Help1 and Help2 assigned explicitly as **Optional**. Leave Help3 unassigned to the type.
5. Open the type's **On-demand staffing** settings. Select Help, set **minimum 0 / desired 1**, and choose Help1 and Help2 as its initial candidates. Save.
6. A new appointment snapshots these settings. Once its email, contract, and event-admission prerequisites are complete, the initial candidates receive their requests. New group requests work even when the old general resource-confirmation setting is disabled.
7. If both decline, the appointment remains confirmed when its other prerequisites are complete. The declined initial candidates' owned allocations are released, and staffing shows **Action required**.
8. Open the booking's **Manage on-demand staffing**, choose Help3, and send the invitation. Help3 receives a private accept/decline link.
9. Accepting checks availability again and adds Help3 only to this appointment. The type's assignments remain Help1 and Help2; the organization group's membership remains all three.

The type configuration also accepts a complete existing replacement group as the initial pool. Partial mappings, individually required duties, and resources already controlled by conditional questions are rejected. Initial optional candidates must use the explicit Optional setting so later changes to organization defaults cannot change the group's duties.

## Minimum and desired staffing

| Minimum | Desired | Result |
| --- | --- | --- |
| 0 | 1 | One optional helper is wanted; a shortage does not block booking confirmation. |
| 1 | 2 | At least one acceptance is required; the second person remains a desired vacancy. |
| 2 | 2 | Two different people must accept before staffing confirmation is complete. |

The desired count is the maximum number of accepted positions in this group. Pending offers do not count as accepted staff. If several candidates reply, only the first valid acceptances up to that count succeed; remaining pending offers become **Not needed**.

The minimum gates confirmation; it does not make unconfirmed standby workers available to public slot calculation. Existing resource and hold rules continue to decide which times can be offered. When an opted-in group's minimum remains unmet, its bookings wait for staff confirmation instead of automatically declining when the initial pool is exhausted.

A person cannot fill two simultaneous positions in an appointment through different groups or duplicate resource records.

## Invitations, deadlines, and automation

### Manual mode

Managers choose a member and send the invitation from the appointment's staffing page. They can deliberately send multiple offers for a vacancy. Sending an on-demand invitation does **not** allocate or block that resource. It also does not grant the recipient access to customer questionnaires, payments, or booking files.

The ordinary configured initial candidates keep their existing reservation until they reply or their offer expires/is superseded. Declining releases only the allocation owned by that staffing request; another valid duty is not detached.

The public invitation shows the business, appointment name, role, time, response deadline, and operational location. It supports accept/decline without signing in. Tokens expire, are invalidated after a response or withdrawal, and are not included in analytics. Queued messages are suppressed if the invitation is no longer valid at delivery time.

### Automatic mode

- After prerequisites, unfilled positions trigger automatic selection if no outstanding offer already covers that position.
- Selection uses the current active group roster, automatic eligibility, priority, valid organization access, and current availability. A person who declined the same appointment is not automatically asked again through another group or resource alias.
- Each automatic offer has a response deadline. Expiry frees an owned initial allocation, where applicable, and allows another candidate to be considered.
- The default response window is **120 minutes**, automatic cutoff is **60 minutes before the appointment**, and cap is **20 on-demand invitations**. All are configurable on the organization group and snapshotted for new sessions.
- An automatic invitation expires no later than its cutoff. Manual invitations can still be sent before the appointment starts and expire no later than its start.
- The cap includes existing on-demand offers for the request, including manually sent offers; it limits further automatic offers. Managers may deliberately continue manually after the automatic cap or cutoff.
- A manager can pause automatic escalation, including while waiting for booking prerequisites. Pausing leaves existing invitations answerable. Withdraw individual pending invitations to invalidate them.
- The scheduler expires offers and retries selection every minute. A queued job also processes changes after creation or a reply. Database locks and unique request/resource records make repeated execution safe.
- A failed external availability check does not authorize allocation. Unexpected infrastructure failures are reported for retry; they are not treated as successful checks.

An unfilled group with no pending responses appears on the manager's dashboard under **Staffing needs attention**. The detail page always shows accepted, pending, minimum, desired, and the full invitation history.

To pause automatic escalation globally during an operational incident, set:

```dotenv
ON_DEMAND_STAFFING_AUTOMATIC_ENABLED=false
```

Rebuild configuration and restart the workers after changing that environment setting. This switch leaves manual offers, private responses, initial configured requests, and minimum-staffing rules operating. It is not a switch that removes existing staffing requirements.

## Availability and appointment lifecycle

On-demand acceptance locks the appointment, staffing request, invitation, and all existing resource aliases for that person. It then checks the remaining position count, current identity and membership, resource access, schedules, holidays, active holds, other scheduled appointments, and fresh external calendars. Time and buffer checks use the appointment's saved interval. The existing resource calendar defaults apply to a group member who is not assigned to the type; no hidden type assignment or calendar override is created.

Configured candidates already holding their initial allocation retain the ordinary confirmation semantics: their identity and eligibility are revalidated, while an external free/busy check is not used to reject their own existing calendar event. A new on-demand allocation always uses the full fresh check.

Accepted on-demand allocations use the existing appointment-resource pivot, availability-cache invalidation, and calendar integration queue. Pending on-demand invitations create no calendar reservation.

- **Cancellation:** pending offers close when the appointment has no active bookings or holds. Cancelling one booking in a shared session does not cancel staffing still needed by its other bookings.
- **Rescheduling into a new session:** original minimum/desired requirements and invitation settings are preserved. Accepted on-demand staff receive a fresh offer for the new time; old consent is not copied. The old session's offers close only if the old session becomes orphaned.
- **Joining an existing session during rescheduling:** its group/minimum/desired requirements must match. A mismatch is rejected instead of rewriting other customers' live bookings or silently dropping requirements.
- **Restoration:** the original saved allocations are rechecked. Accepted staffing resources also undergo the new person-alias conflict checks. Closed unanswered links remain invalid; unmet staffing demand can reopen without reusing them.
- **Removal:** a resource or person referenced by staffing history cannot simply be deleted. Disable the resource when appropriate. Group deactivation prevents new offers/acceptances without erasing past records. Organization deletion retains its existing deliberate deletion workflow and protects history in another surviving organization.

## Deployment instructions

Use a staging copy first, especially when production contains changes beyond the base commit. Run automated tests only against the project's disposable MariaDB testing database; the test suite resets data and must never target production.

### 1. Prepare and check the patch

Keep backups of the current code, production database, `.env`, and uploaded files according to the existing deployment procedure. The patch contains no secrets and does not require changing email or calendar credentials.

Place the patch outside the public web directory. Replace these example paths with the real application root and patch location:

```bash
cd /path/to/appointment.to
git status --short
git rev-parse HEAD
git apply --check /path/to/appointment-to-on-demand-staffing.patch
```

Expected base commit: `482c914a64ec607bc8c24a462913ec4710e2a0d5`.
If the repository has advanced, the patch may still apply cleanly, but review the intervening changes. If the check fails, stop and resolve the difference; do not use `--reject` or force partial application on production. Preserve unrelated local work.

### 2. Apply in a maintenance window

Use `php84` below if that is the PHP 8.4 CLI configured for this application; otherwise substitute the matching CLI binary. Stop/pause the application's queue workers and scheduler through the current process manager/ISPConfig setup, and allow running work to finish. Maintenance mode prevents new web bookings; it does not by itself stop every already-running worker.

```bash
php84 artisan down --retry=60
git apply /path/to/appointment-to-on-demand-staffing.patch
php84 artisan optimize:clear
```

Refresh the production autoloader with Composer using the same PHP runtime. For example, if Composer is a PHP script/PHAR at `/path/to/composer`:

```bash
php84 /path/to/composer dump-autoload --optimize --no-dev --no-scripts
php84 artisan migrate --force
php84 artisan optimize
php84 artisan migrate:status
php84 artisan route:list --path=staffing
php84 artisan schedule:list
```

Do not run `composer update`. The dependency lock file is unchanged. No npm build is needed.

The new migration is `2026_12_20_000001_add_on_demand_staffing`. The schedule must include `appointments:process-staffing` every minute. The existing once-per-minute `artisan schedule:run` cron drives it; an additional cron entry is unnecessary.

### 3. Reload application processes and reopen

Reload/restart the **web** PHP/FastCGI/Apache process used by this site to clear its OPcache. Running an OPcache reset through the CLI does not clear the web process's cache. Use the actual service names on the production host rather than a guessed service command.

Restart the existing queue workers with the updated code and configuration. Keep the existing `default`, `notifications`, and `integrations` queue coverage. Restore the scheduler/cron if it was paused, then reopen the site:

```bash
php84 artisan queue:restart
php84 artisan up
```

For Supervisor/systemd-managed workers that were explicitly stopped, start them through that process manager as well; `queue:restart` is a graceful restart signal, not a replacement for starting a stopped service.

### 4. Verify before enabling real staffing rules

1. Open an existing active booking. Its status, resource assignments, old confirmations, amounts, and calendar information should remain unchanged.
2. Verify the new Resource groups and On-demand staffing screens load.
3. Confirm the migration is applied and the existing scheduler and queue workers are running. Review the normal application log for new errors.
4. In staging or a controlled test appointment with consenting test recipients, exercise Help1/Help2 decline → Help3 invitation → Help3 acceptance. Check that Help3 appears only on that appointment, and that the type assignments are unchanged.
5. Test automatic mode separately before using it for real resources. Selecting automatic mode is the business's authorization for future automatic invitations in new sessions; no real invitation is required merely to validate deployment.

### Tests

On a development/staging checkout with development dependencies and a dedicated test MariaDB database, run:

```bash
php84 artisan test --filter='OnDemandStaffing|StaffingConfiguration|StaffingAvailability|StaffingHttp'
php84 artisan test --filter='ReplacementResourceTest|StaffConfirmationTest|BookingRestorationTest|ReopenAppointmentAvailabilityTest|BookingResourceNotificationTest|AppointmentTypeDuplicationTest'
```

The concurrency test uses separate PHP processes and committed disposable fixtures to check both last-position and cross-appointment races. It requires process creation and the test database. The migration test deliberately removes/reapplies the new schema in the disposable test database and verifies legacy rows are unchanged; it also verifies that rollback cannot erase used staffing history.

### Rollback and containment

Before any staffing requests have been used, application code can be reverted with the normal release procedure or a checked reverse patch while retaining the additive schema:

```bash
git apply -R --check /path/to/appointment-to-on-demand-staffing.patch
```

Only perform the actual reverse application after confirming the feature has not been used and while the same maintenance/worker precautions are in place. Rebuild caches/autoloading and reload web PHP and workers afterward. Keeping the empty extra tables and nullable column avoids unnecessary destructive database work.

**After staffing requests exist, keep the new code and schema until those live requests have been handled.** Old application code does not understand the new minimum-staffing requirements or invitation state. Merely retaining the tables while reverting the code is not a safe feature rollback. Pause automatic escalation if necessary, use maintenance mode for a blocking issue, and prepare a controlled correction that preserves assignments and history.

The migration's `down()` refuses to run while any staffing request exists. Do not bypass that guard, drop the tables, or restore an old database backup over newer live bookings.

## Verification of this release

The exact existing Composer lockfile was used with PHP 8.4.27, Laravel 13.40.0, and disposable MariaDB 10.11.14 databases. No production database or real email/calendar delivery was used for these tests.

| Verification | Result |
| --- | --- |
| Original baseline replacement, confirmation, and restoration checks | 21 passed; 148 assertions |
| Full application regression run | 850 passed; 5,401 assertions; 1 existing Redis integration test skipped |
| Final focused run after the queue-outage and capacity-hold safeguards | 92 passed; 612 assertions |
| Populated legacy database upgrade and used-schema rollback protection | Passed |
| Real concurrent last-position and overlapping-person acceptances | Passed |
| Fresh migration and production configuration/event/route/view compilation | Passed |
| Staffing route registration and every-minute scheduler registration | Passed |

The skipped existing integration test requires `RUN_REDIS_TESTS=1` and a dedicated Redis test instance. The final focused run includes all new staffing suites and the relevant legacy replacement, confirmation, and restoration tests. The two test-run counts describe separate runs and must not be added as a count of distinct tests.

## Implementation map

- `ResourceGroup` / `resource_group_members`: organization roster and defaults.
- `AppointmentTypeStaffingGroup` / `appointment_type_staffing_candidates`: future session requirements and initial pool.
- `StaffingRequest` / `StaffingInvitation`: session snapshot, offers, responses, ownership, and history.
- `StaffingService`: snapshot, manual invite, expiry, escalation, acceptance, release, and lifecycle.
- `StaffingAvailabilityService`: fresh scheduling/calendar checks and person-level locking.
- `ProcessStaffingRequest` and `appointments:process-staffing`: queued processing and scheduler recovery.
- The existing booking workflow, resource confirmations, rescheduling, restoration, calendar queue, and resource-allocation cache hooks receive small scoped integrations.

All feature documentation stays in `docs/`; the only root Markdown exception remains `README.md`.
