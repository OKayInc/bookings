# Automatic tips on recorded payments

In a booking, open **Verify offline payment / review balance** and enter the actual amount received. The read-only Tip field previews the excess over the full remaining balance. The server recalculates the split while holding the booking lock.

For a CAD 50 appointment with CAD 20 already received, entering CAD 40 records CAD 30 toward the appointment and CAD 10 as a tip. Total received is CAD 60; the appointment price stays CAD 50 and the outstanding balance is zero. Paying CAD 30 when the initial retainer is CAD 20 and nothing has been paid yet creates no tip: it leaves CAD 20 outstanding.

Staff can also record a tip after the appointment is fully paid. Receipt history, payment activity and the customer's booking page identify tips separately. No appointment-type setting is needed.

## Accounting and refunds

- Each payment keeps the full receipt in `amount_minor` and its tip portion in `tip_amount_minor`.
- Booking `paid_minor` and `refunded_minor` contain appointment funds only. `tip_paid_minor` and `tip_refunded_minor` track tips separately. Existing receipts and refunds default to zero tips and are not reclassified.
- Tips do not change the appointment price, retainer, refundable deposit or amount owed. Repeating a receipt token or verified transfer reuses the original receipt and split.
- Manual refunds return remaining tips first, then appointment payments; refundable deposits still use their separate control. Pending refunds reserve funds but do not reduce received totals until completed.
- Cancellation refunds return tips in full and apply the existing cancellation percentage to appointment charges. Offline refunds still require staff to send the money externally and confirm completion.
- Genuine duplicate online captures remain subject to the existing excess-refund handling. Tips are excluded from that calculation. Online checkout does not gain a customer tip selector in this change.

## Apply

Based on `OKayInc/bookings` main at `6edcef3`.

Save the patch in your application directory, then run there:

```bash
git apply --check appointment-to-automatic-tips.patch
git apply appointment-to-automatic-tips.patch
php84 artisan migrate --force
php84 artisan optimize:clear
php84 artisan queue:restart
```

Reload the site's PHP-FPM service if OPcache timestamp checks are disabled. The migration is required before the new payment code handles requests; use your normal deployment maintenance window. No Composer dependency changes or frontend build are required.

Do not roll back the tip columns after recording tips: that would discard the allocation needed to distinguish tips from appointment funds.

## Validation

The feature tests cover the CAD 20 + CAD 40 example, exact and partial payments, additional tips after payment, receipt retries, transfer-reference deduplication, staff permissions, invalid amounts, customer/staff display, cancellation refunds, partial refunds and deposit separation. JavaScript tests cover precise cent calculations and zero-/three-decimal currencies.

Verified with PHP 8.4 and an isolated MariaDB database: 63 PHP tests passed (324 assertions), plus 2 JavaScript tests. PHP syntax checks and patch whitespace checks passed.
