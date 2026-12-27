# Staff / Resource Confirmation

M6 converts the old `requires_resource_confirmation` flag into a complete workflow and snapshots the flag onto each booking so later appointment-type edits do not rewrite history.

## Resource snapshots

Confirmations are created from `appointment_resources`, not from the current appointment-type configuration. This is intentional: required/optional state was snapshotted when the appointment/session was reserved.

Only resources connected to a `Person` get response records. Email notifications are sent when that person has a primary email address; a missing email still leaves a required confirmation pending rather than silently approving it. Rooms/equipment still constrain availability when required but cannot click Accept/Decline.

## Required vs optional

- Required person-resource pending: booking remains `pending_staff_confirmation`.
- Required person-resource declined: booking becomes `declined`.
- All required person-resources accepted: booking progresses to `pending_payment` or `confirmed`.
- Optional person-resource pending/declined: does not block progression.

## Client email after required availability is confirmed

When a booking leaves `pending_staff_confirmation`:

- If no initial payment is outstanding, the existing booking-confirmation email is queued.
- If an initial payment is outstanding, a booking update is now queued immediately confirming
  required staff availability and reminding the client of the remaining initial deposit/payment.
  For example: “Please don't forget the initial CAD 20.00 deposit/payment.”
- The reminder uses the booking's saved payment amount and currency, subtracts recorded payments,
  and does not request a later balance when only a retainer is currently due. Legacy bookings
  without an initial-payment snapshot use the same fallback as the booking-status calculation.
- Optional replies do not delay the email. Subsequent optional replies and unchanged status
  refreshes do not send another availability update. Required staffing-group minimums use the
  same workflow; reaching a desired count above the minimum is not necessary.
- A booking awaiting payment stays `pending_payment`. Recording the required initial payment
  subsequently sends the existing final booking-confirmation email.

The email uses the existing `booking_status` attendee template and `notifications` queue after
transaction commit. Custom templates should include `{{message}}` to display the update and
payment reminder. Delivery still requires a running notification worker and working mail transport.

This change requires no migration or Composer dependency update. After applying it, run
`php84 artisan optimize:clear` and `php84 artisan queue:restart` from the application directory.
Reload PHP-FPM/OPcache if the production setup does not automatically pick up changed PHP files.
Existing bookings already at `pending_payment` are not automatically emailed retroactively.

## Response channels

Staff can respond:

1. Authenticated backend: **My confirmations** or the booking detail page.
2. Private email link: opens a no-login confirmation page and then submits Accept/Decline.

The email GET link itself does not mutate state, which prevents mail scanners from accidentally accepting/declining an appointment.

## Rescheduling

A reschedule invalidates/deletes the old resource-confirmation set and generates fresh confirmations for the newly reserved appointment resources. Staff approval of the old time is never silently reused for a new time.
