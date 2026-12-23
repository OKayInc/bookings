# Booking list search and sorting

The `/bookings` page defaults to appointment start date, descending (latest date first). Previously it used the booking creation date. All seven column headings toggle ascending/descending order, show an arrow, and expose the active direction to screen readers.

Search matches part of a booking reference, client full name, email, phone or appointment type name. `%`, `_` and `!` are treated literally. Filters for appointment type, booking status, payment status and inclusive appointment date range can be combined. Appointment types belong to the active organization, including inactive types with historical bookings.

The organization timezone is used for displayed appointment times and date-range boundaries. End dates include the full local day, including daylight-saving transitions. Booking detail pages retain their existing timezone behavior.

Search and sorting happen in SQL before pagination (50 rows per page). Pagination retains filters and sorting; searching or changing a heading returns to page one. Clear filters restores the default list. Existing scheduling permissions and organization isolation remain enforced. No booking records or payment workflows are modified.

## Validation and deployment

No database migration or frontend build is required. After merging and pulling the changes, clear compiled views with `php84 artisan view:clear`. Reload PHP OPcache using the normal production procedure if it does not pick up changed PHP files.

Run the feature tests with the project's dedicated MariaDB test database (never production):

```bash
php84 artisan test --filter=BookingIndexTest
```

The new tests cover both sort directions, appointment vs. creation dates, all search fields, literal wildcards, combined filters, DST date boundaries, organization isolation, authorization, input validation and pagination. They were added but could not be executed in the editing workspace because PHP and MariaDB were unavailable.
