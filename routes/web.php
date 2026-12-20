<?php

use App\Http\Controllers\AppointmentContractTemplateController;
use App\Http\Controllers\AppointmentController;
use App\Http\Controllers\AppointmentTypeController;
use App\Http\Controllers\AppointmentTypeInvitationController;
use App\Http\Controllers\AppointmentQuestionController;
use App\Http\Controllers\AppointmentTypeCalendarController;
use App\Http\Controllers\CalendarConnectionController;
use App\Http\Controllers\AvailabilityController;
use App\Http\Controllers\AvailabilityExceptionController;
use App\Http\Controllers\AvailabilityPreviewController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\BookingOutcomeReviewController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerReputationSettingsController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\PlanWebhookController;
use App\Http\Controllers\PlatformPlanController;
use App\Http\Controllers\PlatformUserImpersonationController;
use App\Http\Controllers\GalleryPhotoController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\OrganizationAddressController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\OrganizationSettingsController;
use App\Http\Controllers\OrganizationInvitationAcceptanceController;
use App\Http\Controllers\OrganizationMemberController;
use App\Http\Controllers\OrganizationHolidayController;
use App\Http\Controllers\PaymentSettingsController;
use App\Http\Controllers\PaymentRuleController;
use App\Http\Controllers\PublicPaymentController;
use App\Http\Controllers\PublicSeoController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\BookingRefundController;
use App\Http\Controllers\CouponController;
use App\Http\Controllers\PublicCouponController;
use App\Http\Controllers\PublicAppointmentTypeController;
use App\Http\Controllers\PublicBookingController;
use App\Http\Controllers\PublicBookingManageController;
use App\Http\Controllers\ResourceController;
use App\Http\Controllers\StaffConfirmationController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\EventAdmissionApprovalController;
use App\Http\Controllers\ScheduleProposalController;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

require __DIR__.'/offline-payments.php';

Route::view('/', 'home')->name('home');
Route::view('/pricing', 'pricing')->name('pricing');
Route::get('/robots.txt', [PublicSeoController::class, 'robots'])->name('seo.robots');
Route::get('/sitemap.xml', [PublicSeoController::class, 'sitemap'])->name('seo.sitemap');

Route::view('/a/privacy.html', 'legal.privacy')->name('legal.privacy');
Route::view('/a/terms.html', 'legal.terms')->name('legal.terms');

Route::post('/payments/webhooks/{organization}/{provider}', PaymentWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('payments.webhooks');
Route::post('/plans/stripe/webhook', PlanWebhookController::class)
    ->middleware('throttle:240,1')
    ->name('plans.stripe.webhook');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store']);
    Route::get('/register', [RegisterController::class, 'create'])->name('register');
    Route::post('/register', [RegisterController::class, 'store']);
});

Route::get('/o/{organizationSlug}', [PublicAppointmentTypeController::class, 'index'])
    ->name('public.appointment-types.index');
Route::get('/o/{organizationSlug}/gift-cards', [PublicCouponController::class, 'index'])->name('public.coupons.index');
Route::get('/o/{organizationSlug}/gift-cards/{couponOffer}', [PublicCouponController::class, 'show'])->name('public.coupons.show');
Route::post('/o/{organizationSlug}/gift-cards/{couponOffer}', [PublicCouponController::class, 'purchase'])->middleware('throttle:20,1')->name('public.coupons.purchase');
Route::get('/gift-card/{token}', [PublicCouponController::class, 'view'])->name('public.coupons.view');
Route::post('/gift-card/{token}/use', [PublicCouponController::class, 'startBooking'])->middleware('throttle:30,1')->name('public.coupons.use');
Route::get('/gift-card/{token}/appointments', [PublicCouponController::class, 'appointments'])->name('public.coupons.appointments');
Route::post('/gift-card/{token}/appointments/{appointmentType}', [PublicCouponController::class, 'chooseAppointment'])->middleware('throttle:30,1')->name('public.coupons.appointments.choose');
Route::post('/gift-card/{token}/unlock', [PublicCouponController::class, 'unlock'])->middleware('throttle:10,1')->name('public.coupons.unlock');
Route::get('/gift-card/{token}/qr.svg', [PublicCouponController::class, 'qr'])->name('public.coupons.qr');
Route::get('/coupon-payment/{payment}/{token}/stripe-return', [PublicCouponController::class, 'stripeReturn'])->middleware('throttle:30,1')->name('public.coupon-payments.stripe.return');
Route::get('/coupon-payment/{payment}/{token}/paypal-return', [PublicCouponController::class, 'paypalReturn'])->middleware('throttle:30,1')->name('public.coupon-payments.paypal.return');
Route::get('/coupon-payment/{payment}/{token}/cancel', [PublicCouponController::class, 'cancelPayment'])->middleware('throttle:30,1')->name('public.coupon-payments.cancel');
Route::get('/o/{organizationSlug}/a/{appointmentSlug}', [PublicAppointmentTypeController::class, 'show'])
    ->name('public.appointment-types.show');
Route::post('/o/{organizationSlug}/a/{appointmentSlug}/unlock', [PublicAppointmentTypeController::class, 'unlockPassword'])
    ->middleware('throttle:10,1')
    ->name('public.appointment-types.unlock');
Route::get('/o/{organizationSlug}/u/{token}', [PublicAppointmentTypeController::class, 'showUnlisted'])
    ->name('public.appointment-types.unlisted');
Route::get('/o/{organizationSlug}/i/{token}', [PublicAppointmentTypeController::class, 'showInvited'])
    ->name('public.appointment-types.invited');


Route::get('/book/type/{appointmentType}/slots', [PublicBookingController::class, 'slots'])
    ->name('public.booking.slots');
Route::post('/book/type/{appointmentType}/holds', [PublicBookingController::class, 'hold'])
    ->middleware('throttle:30,1')
    ->name('public.booking.holds.store');
Route::get('/book/hold/{token}', [PublicBookingController::class, 'editHold'])
    ->name('public.booking-holds.edit');
Route::post('/book/hold/{token}/quote', [PublicBookingController::class, 'quote'])
    ->middleware('throttle:60,1')
    ->name('public.booking-holds.quote');
Route::post('/book/hold/{token}', [PublicBookingController::class, 'store'])
    ->middleware('throttle:20,1')
    ->name('public.booking-holds.store');
Route::get('/book/hold/{token}/contract', [PublicBookingController::class, 'contract'])
    ->name('public.booking-holds.contract');
Route::get('/booking/received/{reference}', [PublicBookingController::class, 'received'])
    ->name('public.bookings.received');
Route::get('/booking/verify/{booking}/{token}', [PublicBookingManageController::class, 'verify'])
    ->middleware('throttle:20,1')
    ->name('public.bookings.verify');
Route::get('/booking/manage/{booking}/{token}', [PublicBookingManageController::class, 'show'])
    ->name('public.bookings.manage');
Route::post('/booking/manage/{booking}/{token}/contract', [PublicBookingManageController::class, 'uploadContract'])
    ->middleware('throttle:20,1')
    ->name('public.bookings.contract.upload');
Route::get('/booking/manage/{booking}/{token}/contract-template', [PublicBookingManageController::class, 'contractTemplate'])
    ->name('public.bookings.contract-template');
Route::get('/booking/manage/{booking}/{token}/signed-files/{file}', [PublicBookingManageController::class, 'signedFile'])
    ->name('public.bookings.signed-file');
Route::get('/booking/manage/{booking}/{token}/answer-files/{file}', [PublicBookingManageController::class, 'answerFile'])
    ->name('public.bookings.answer-file');
Route::get('/booking/manage/{booking}/{token}/tickets/{ticket}', [PublicBookingManageController::class, 'ticket'])
    ->name('public.bookings.tickets.show');
Route::post('/booking/manage/{booking}/{token}/cancel', [PublicBookingManageController::class, 'cancel'])
    ->middleware('throttle:10,1')->name('public.bookings.cancel');
Route::get('/booking/manage/{booking}/{token}/reschedule/slots', [PublicBookingManageController::class, 'rescheduleSlots'])
    ->middleware('throttle:60,1')->name('public.bookings.reschedule.slots');
Route::post('/booking/manage/{booking}/{token}/reschedule', [PublicBookingManageController::class, 'reschedule'])
    ->middleware('throttle:10,1')->name('public.bookings.reschedule');
Route::post('/booking/manage/{booking}/{token}/schedule-proposals/{proposal}', [PublicBookingManageController::class, 'respondScheduleProposal'])
    ->middleware('throttle:20,1')->name('public.bookings.schedule-proposals.respond');
Route::post('/booking/manage/{booking}/{token}/payments', [PublicPaymentController::class, 'start'])
    ->middleware('throttle:20,1')->name('public.payments.start');
Route::get('/payment/{payment}/{token}/stripe-return', [PublicPaymentController::class, 'stripeReturn'])
    ->middleware('throttle:30,1')->name('public.payments.stripe.return');
Route::get('/payment/{payment}/{token}/paypal-return', [PublicPaymentController::class, 'paypalReturn'])
    ->middleware('throttle:30,1')->name('public.payments.paypal.return');
Route::get('/payment/{payment}/{token}/cancel', [PublicPaymentController::class, 'cancel'])
    ->middleware('throttle:30,1')->name('public.payments.cancel');

Route::get('/schedule-proposal/{proposal}/{token}', [ScheduleProposalController::class, 'show'])
    ->name('public.schedule-proposals.show');
Route::post('/schedule-proposal/{proposal}/{token}', [ScheduleProposalController::class, 'respond'])
    ->middleware('throttle:20,1')
    ->name('public.schedule-proposals.respond');

Route::get('/staff-confirmation/{confirmation}/{token}', [StaffConfirmationController::class, 'show'])
    ->name('public.staff-confirmations.show');
Route::post('/staff-confirmation/{confirmation}/{token}', [StaffConfirmationController::class, 'respond'])
    ->middleware('throttle:20,1')
    ->name('public.staff-confirmations.respond');

Route::get('/event-admission/{approval}/{token}', [EventAdmissionApprovalController::class, 'show'])
    ->name('public.event-admission-approvals.show');
Route::post('/event-admission/{approval}/{token}', [EventAdmissionApprovalController::class, 'respond'])
    ->middleware('throttle:20,1')->name('public.event-admission-approvals.respond');
Route::get('/event-admission/{approval}/{token}/answer-files/{file}', [EventAdmissionApprovalController::class, 'answerFile'])
    ->name('public.event-admission-approvals.answer-file');

Route::get('/booking-outcome/{booking}', [BookingOutcomeReviewController::class, 'show'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('public.booking-outcome-review.show');
Route::post('/booking-outcome/{booking}', [BookingOutcomeReviewController::class, 'store'])
    ->middleware(['signed', 'throttle:20,1'])
    ->name('public.booking-outcome-review.store');

Route::get('/organization-invitation/{token}', [OrganizationInvitationAcceptanceController::class, 'show'])
    ->middleware('throttle:30,1')
    ->name('organization-invitations.show');
Route::post('/organization-invitation/{token}', [OrganizationInvitationAcceptanceController::class, 'accept'])
    ->middleware('throttle:10,1')
    ->name('organization-invitations.accept');

Route::get('/email/verify/{id}/{hash}', function (
    Request $request,
    string $id,
    string $hash
): RedirectResponse {
    $user = User::whereUuid($id)->firstOrFail();

    abort_unless(
        hash_equals(
            sha1($user->getEmailForVerification()),
            $hash
        ),
        403
    );

    if (! $user->hasVerifiedEmail() && $user->markEmailAsVerified()) {
        event(new Verified($user));
    }

    if ($request->user()?->is($user)) {
        return redirect()->route('dashboard')->with('success', 'Email address verified.');
    }

    return redirect()->route('login')
        ->with('success', 'Email address verified. You may now sign in.');
})->middleware(['signed', 'throttle:6,1'])->name('verification.verify');

Route::get('/calendar-connections/oauth/{provider}/callback', [CalendarConnectionController::class, 'callback'])
    ->middleware('throttle:20,1')
    ->name('calendar-connections.callback');

Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::post('/platform/impersonation', [PlatformUserImpersonationController::class, 'store'])
        ->middleware('throttle:30,1')->name('platform.impersonation.store');
    Route::delete('/platform/impersonation', [PlatformUserImpersonationController::class, 'destroy'])
        ->middleware('throttle:30,1')->name('platform.impersonation.destroy');

    Route::get('/account/password', [PasswordController::class, 'edit'])->name('account.password.edit');
    Route::put('/account/password', [PasswordController::class, 'update'])
        ->middleware('throttle:6,1')->name('account.password.update');

    Route::get('/email/verify', fn () => view('auth.verify-email'))
        ->name('verification.notice');
    Route::post('/email/verification-notification', function (Request $request): RedirectResponse {
        if ($request->user()->hasVerifiedEmail()) {
            return redirect()->route('dashboard');
        }

        $request->user()->sendEmailVerificationNotification();

        return back()->with('message', 'Verification link sent.');
    })->middleware('throttle:6,1')->name('verification.send');
});

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('/appointments/{appointment}', [AppointmentController::class, 'show'])->name('appointments.show');
    Route::get('/onboarding', [OnboardingController::class, 'show'])->name('onboarding.show');
    Route::post('/onboarding', [OnboardingController::class, 'store'])->name('onboarding.store');
    Route::post('/onboarding/skip', [OnboardingController::class, 'skip'])->name('onboarding.skip');

    Route::middleware('can:manage-platform')->prefix('platform/plans')->name('platform.plans.')->group(function (): void {
        Route::get('/', [PlatformPlanController::class, 'index'])->name('index');
        Route::post('/organizations/{organization}/grant', [PlatformPlanController::class, 'grant'])->name('grants.store');
        Route::delete('/grants/{grant}', [PlatformPlanController::class, 'revoke'])->name('grants.destroy');
        Route::post('/promotion-codes', [PlatformPlanController::class, 'createPromotion'])->name('promotions.store');
        Route::delete('/promotion-codes/{promotionCode}', [PlatformPlanController::class, 'disablePromotion'])->name('promotions.destroy');
    });
    Route::get('/organizations', [OrganizationController::class, 'index'])->name('organizations.index');
    Route::get('/organizations/create', [OrganizationController::class, 'create'])->name('organizations.create');
    Route::post('/organizations', [OrganizationController::class, 'store'])->name('organizations.store');
    Route::get('/organizations/{organization}/edit', [OrganizationController::class, 'edit'])->name('organizations.edit');
    Route::put('/organizations/{organization}', [OrganizationController::class, 'update'])->name('organizations.update');
    Route::prefix('/organizations/{organization}/addresses')->name('organizations.addresses.')->group(function (): void {
        Route::get('/', [OrganizationAddressController::class, 'index'])->name('index');
        Route::post('/autocomplete', [OrganizationAddressController::class, 'autocomplete'])->middleware('throttle:60,1,organization-address-autocomplete:')->name('autocomplete');
        Route::post('/verify', [OrganizationAddressController::class, 'verify'])->middleware('throttle:20,1,organization-address-verify:')->block(15, 15)->name('verify');
        Route::post('/confirm', [OrganizationAddressController::class, 'confirm'])->block(15, 15)->name('confirm');
        Route::get('/{address}/edit', [OrganizationAddressController::class, 'edit'])->whereUuid('address')->name('edit');
        Route::delete('/{address}', [OrganizationAddressController::class, 'destroy'])->whereUuid('address')->name('destroy');
    });
    Route::post('/organizations/{organization}/gallery-photos', [GalleryPhotoController::class, 'storeForOrganization'])->name('organizations.gallery-photos.store');
    Route::patch('/gallery-photos/{galleryPhoto}', [GalleryPhotoController::class, 'update'])->name('gallery-photos.update');
    Route::delete('/gallery-photos/{galleryPhoto}', [GalleryPhotoController::class, 'destroy'])->name('gallery-photos.destroy');
    Route::delete('/organizations/{organization}', [OrganizationController::class, 'destroy'])->name('organizations.destroy');
    Route::post('/organizations/{organization}/switch', [OrganizationController::class, 'switch'])->name('organizations.switch');

    Route::middleware('organization')->group(function (): void {
        Route::get('/plan', [PlanController::class, 'index'])->name('plans.index');
        Route::post('/plan/checkout', [PlanController::class, 'checkout'])->middleware('throttle:10,1')->name('plans.checkout');
        Route::get('/plan/checkout-return', [PlanController::class, 'checkoutReturn'])->name('plans.checkout-return');
        Route::post('/plan/portal', [PlanController::class, 'portal'])->middleware('throttle:10,1')->name('plans.portal');
        Route::post('/plan/cancel', [PlanController::class, 'cancel'])->middleware('throttle:10,1')->name('plans.cancel');
        Route::put('/plan/add-ons', [PlanController::class, 'updateAddons'])->name('plans.addons.update');
        Route::post('/plan/promotion', [PlanController::class, 'redeem'])->middleware('throttle:10,1')->name('plans.promotion.redeem');
        Route::patch('/plan/branding', [PlanController::class, 'branding'])->name('plans.branding.update');
        Route::get('/webhooks/documentation', [\App\Http\Controllers\OutgoingWebhookController::class, 'guide'])->name('webhooks.guide');
        Route::get('/webhooks', [\App\Http\Controllers\OutgoingWebhookController::class, 'index'])->name('webhooks.index');
        Route::post('/webhooks', [\App\Http\Controllers\OutgoingWebhookController::class, 'store'])->middleware('throttle:10,1')->name('webhooks.store');
        Route::put('/webhooks/{webhook}', [\App\Http\Controllers\OutgoingWebhookController::class, 'update'])->whereUuid('webhook')->middleware('throttle:10,1')->name('webhooks.update');
        Route::delete('/webhooks/{webhook}', [\App\Http\Controllers\OutgoingWebhookController::class, 'destroy'])->whereUuid('webhook')->name('webhooks.destroy');
        foreach (['toggle', 'rotate', 'test'] as $action) {
            Route::post('/webhooks/{webhook}/'.$action, [\App\Http\Controllers\OutgoingWebhookController::class, $action])->whereUuid('webhook')->middleware('throttle:10,1')->name('webhooks.'.$action);
        }
        Route::get('/webhook-deliveries/{delivery}', [\App\Http\Controllers\OutgoingWebhookController::class, 'show'])->whereUuid('delivery')->name('webhooks.deliveries.show');
        Route::post('/webhook-deliveries/{delivery}/retry', [\App\Http\Controllers\OutgoingWebhookController::class, 'retry'])->whereUuid('delivery')->middleware('throttle:10,1')->name('webhooks.deliveries.retry');
        Route::get('/api-keys', [\App\Http\Controllers\ApiKeyController::class, 'index'])->name('api-keys.index');
        Route::post('/api-keys', [\App\Http\Controllers\ApiKeyController::class, 'update'])->middleware('throttle:10,1')->name('api-keys.update');
        Route::get('/dashboard', DashboardController::class)->name('dashboard');
        Route::get('/admin/health', HealthController::class)->name('admin.health');
        Route::get('/email-templates', [\App\Http\Controllers\AttendeeEmailTemplateController::class, 'edit'])->name('email-templates.edit');
        Route::put('/email-templates', [\App\Http\Controllers\AttendeeEmailTemplateController::class, 'update'])->name('email-templates.update');
        Route::delete('/email-templates', [\App\Http\Controllers\AttendeeEmailTemplateController::class, 'destroy'])->name('email-templates.destroy');
        Route::get('/settings', [OrganizationSettingsController::class, 'edit'])->name('settings.edit');
        Route::put('/settings', [OrganizationSettingsController::class, 'update'])->name('settings.update');
        Route::get('/payment-settings', [PaymentSettingsController::class, 'edit'])->name('payment-settings.edit');
        Route::put('/payment-settings', [PaymentSettingsController::class, 'update'])->name('payment-settings.update');
        Route::post('/payment-rules', [PaymentRuleController::class, 'store'])->name('payment-rules.store');
        Route::patch('/payment-rules/{paymentRule}/toggle', [PaymentRuleController::class, 'toggle'])->name('payment-rules.toggle');
        Route::delete('/payment-rules/{paymentRule}', [PaymentRuleController::class, 'destroy'])->name('payment-rules.destroy');
        Route::get('/coupons', [CouponController::class, 'index'])->name('coupons.index');
        Route::post('/coupons/offers', [CouponController::class, 'storeOffer'])->name('coupons.offers.store');
        Route::patch('/coupons/offers/{couponOffer}/toggle', [CouponController::class, 'toggleOffer'])->name('coupons.offers.toggle');
        Route::post('/coupons/manual', [CouponController::class, 'storeManual'])->name('coupons.manual.store');
        Route::get('/coupons/{coupon}', [CouponController::class, 'show'])->name('coupons.show');
        Route::delete('/coupons/{coupon}', [CouponController::class, 'destroy'])->name('coupons.destroy');
        Route::post('/coupons/{coupon}/refunds/{refund}/retry', [CouponController::class, 'retryRefund'])->name('coupons.refunds.retry');

        Route::get('/calendar-connections', [CalendarConnectionController::class, 'index'])->name('calendar-connections.index');
        Route::get('/calendar-connections/resources/{resource}/{provider}/connect', [CalendarConnectionController::class, 'connect'])->name('calendar-connections.connect');
        Route::post('/calendar-connections/{connection}/refresh', [CalendarConnectionController::class, 'refresh'])->name('calendar-connections.refresh');
        Route::delete('/calendar-connections/{connection}', [CalendarConnectionController::class, 'destroy'])->name('calendar-connections.destroy');

        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('/customers/settings', [CustomerReputationSettingsController::class, 'edit'])->name('customers.settings.edit');
        Route::put('/customers/settings', [CustomerReputationSettingsController::class, 'update'])->name('customers.settings.update');
        Route::get('/customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
        Route::post('/customers/{customer}/bookings/{booking}/outcome', [CustomerController::class, 'outcome'])->name('customers.bookings.outcome');
        Route::post('/customers/{customer}/access', [CustomerController::class, 'access'])->name('customers.access.store');
        Route::post('/customers/{customer}/access/{entry}/approve', [CustomerController::class, 'approveAccess'])->name('customers.access.approve');
        Route::post('/customers/{customer}/access/{entry}/resolve', [CustomerController::class, 'resolveAccess'])->name('customers.access.resolve');

        Route::get('/bookings', [BookingController::class, 'index'])->name('bookings.index');
        Route::get('/bookings/{booking}', [BookingController::class, 'show'])->name('bookings.show');
        Route::post('/bookings/{booking}/confirmations/{confirmation}/respond', [BookingController::class, 'respondConfirmation'])->name('bookings.confirmations.respond');
        Route::post('/bookings/{booking}/confirmations/{confirmation}/remind', [BookingController::class, 'remindConfirmation'])->name('bookings.confirmations.remind');
        Route::post('/bookings/{booking}/event-admission/{approval}/respond', [BookingController::class, 'respondEventAdmission'])->name('bookings.event-admission.respond');
        Route::post('/bookings/{booking}/cancel', [BookingController::class, 'cancel'])->name('bookings.cancel');
        Route::post('/bookings/{booking}/restore', [BookingController::class, 'restore'])->name('bookings.restore');
        Route::post('/bookings/{booking}/refunds', [BookingRefundController::class, 'store'])->name('bookings.refunds.store');
        Route::post('/bookings/{booking}/deposit-override', [BookingController::class, 'overrideDeposit'])->name('bookings.deposit-override');
        Route::post('/bookings/{booking}/deposit-refunds', [BookingRefundController::class, 'deposit'])->name('bookings.deposit-refunds.store');
        Route::post('/bookings/{booking}/refunds/{refund}/retry', [BookingRefundController::class, 'retry'])->name('bookings.refunds.retry');
        Route::post('/bookings/{booking}/conference/retry', [BookingController::class, 'retryConference'])->name('bookings.conference.retry');
        Route::get('/bookings/{booking}/schedule-proposal/slots', [BookingController::class, 'scheduleProposalSlots'])->name('bookings.schedule-proposals.slots');
        Route::post('/bookings/{booking}/schedule-proposals', [BookingController::class, 'createScheduleProposal'])->name('bookings.schedule-proposals.store');
        Route::post('/bookings/{booking}/schedule-proposals/{proposal}/withdraw', [BookingController::class, 'withdrawScheduleProposal'])->name('bookings.schedule-proposals.withdraw');
        Route::get('/my-confirmations', [StaffConfirmationController::class, 'mine'])->name('staff-confirmations.mine');
        Route::post('/bookings/{booking}/contract-submissions/{submission}/review', [BookingController::class, 'reviewContract'])
            ->name('bookings.contract.review');
        Route::get('/bookings/{booking}/signed-files/{file}', [BookingController::class, 'signedFile'])
            ->name('bookings.signed-file');
        Route::get('/bookings/{booking}/answer-files/{file}', [BookingController::class, 'answerFile'])
            ->name('bookings.answer-file');
        Route::get('/tickets/check-in', [TicketController::class, 'index'])->name('tickets.index');
        Route::post('/tickets/check-in', [TicketController::class, 'checkIn'])->name('tickets.check-in');
        Route::post('/tickets/{ticket}/undo-check-in', [TicketController::class, 'undo'])->name('tickets.undo');
        Route::get('/bookings/{booking}/tickets/{ticket}', [TicketController::class, 'show'])->name('tickets.show');

        Route::get('/availability', [AvailabilityController::class, 'index'])->name('availability.index');
        Route::get('/availability/holidays', [OrganizationHolidayController::class, 'index'])->name('availability.holidays.index');
        Route::patch('/availability/holidays/region', [OrganizationHolidayController::class, 'updateRegion'])->name('availability.holidays.region.update');
        Route::post('/availability/holidays', [OrganizationHolidayController::class, 'store'])->name('availability.holidays.store');
        Route::patch('/availability/holidays/{holiday}/toggle', [OrganizationHolidayController::class, 'toggle'])->name('availability.holidays.toggle');
        Route::delete('/availability/holidays/{holiday}', [OrganizationHolidayController::class, 'destroy'])->name('availability.holidays.destroy');
        Route::get('/availability/organization/edit', [AvailabilityController::class, 'editOrganization'])->name('availability.organization.edit');
        Route::put('/availability/organization', [AvailabilityController::class, 'updateOrganization'])->name('availability.organization.update');
        Route::get('/availability/resources/{resource}/edit', [AvailabilityController::class, 'editResource'])->name('availability.resources.edit');
        Route::put('/availability/resources/{resource}', [AvailabilityController::class, 'updateResource'])->name('availability.resources.update');
        Route::delete('/availability/resources/{resource}', [AvailabilityController::class, 'resetResource'])->name('availability.resources.reset');
        Route::get('/availability/appointment-types/{appointmentType}/edit', [AvailabilityController::class, 'editAppointmentType'])->name('availability.appointment-types.edit');
        Route::put('/availability/appointment-types/{appointmentType}', [AvailabilityController::class, 'updateAppointmentType'])->name('availability.appointment-types.update');
        Route::delete('/availability/appointment-types/{appointmentType}', [AvailabilityController::class, 'resetAppointmentType'])->name('availability.appointment-types.reset');
        Route::post('/availability/schedules/{schedule}/exceptions', [AvailabilityExceptionController::class, 'store'])->name('availability.exceptions.store');
        Route::delete('/availability/schedules/{schedule}/exceptions/{exception}', [AvailabilityExceptionController::class, 'destroy'])->name('availability.exceptions.destroy');
        Route::get('/availability/preview', AvailabilityPreviewController::class)->name('availability.preview');

        Route::patch('/resources/{resource}/organization-settings', [ResourceController::class, 'updateOrganizationSettings'])->name('resources.organization-settings.update');
        Route::get('/resource-sharing', [\App\Http\Controllers\ResourceSharingController::class, 'index'])->name('resource-sharing.index');
        Route::post('/resource-sharing/invite', [\App\Http\Controllers\ResourceSharingController::class, 'invite'])->middleware('throttle:10,1')->name('resource-sharing.invite');
        Route::post('/resource-sharing/accept', [\App\Http\Controllers\ResourceSharingController::class, 'accept'])->middleware('throttle:10,1')->name('resource-sharing.accept');
        Route::post('/resource-sharing/{invitation}/revoke', [\App\Http\Controllers\ResourceSharingController::class, 'revoke'])->middleware('throttle:20,1')->name('resource-sharing.revoke');
        Route::resource('resources', ResourceController::class)->except(['show']);
        Route::resource('resource-groups', \App\Http\Controllers\ResourceGroupController::class)
            ->parameters(['resource-groups' => 'resourceGroup'])->except(['show', 'destroy']);
        Route::get('/organization-members', [OrganizationMemberController::class, 'index'])->name('organization-members.index');
        Route::post('/organization-member-invitations', [OrganizationMemberController::class, 'store'])->name('organization-members.invitations.store');
        Route::delete('/organization-member-invitations/{invitation}', [OrganizationMemberController::class, 'destroy'])->name('organization-members.invitations.destroy');
        Route::patch('/organization-members/{membership}/status', [OrganizationMemberController::class, 'updateStatus'])->name('organization-members.status.update');
        Route::get('/appointment-types/{appointmentType}/contract-template', [AppointmentContractTemplateController::class, 'download'])
            ->name('appointment-types.contract-template.download');
        Route::post('/appointment-types/{appointmentType}/invitations', [AppointmentTypeInvitationController::class, 'store'])
            ->name('appointment-types.invitations.store');
        Route::delete('/appointment-types/{appointmentType}/invitations/{invitation}', [AppointmentTypeInvitationController::class, 'destroy'])
            ->name('appointment-types.invitations.destroy');
        Route::post('/appointment-types/{appointmentType}/duplicate', [AppointmentTypeController::class, 'duplicate'])
            ->name('appointment-types.duplicate');
        Route::patch('/appointment-types/{appointmentType}/disable', [AppointmentTypeController::class, 'disable'])
            ->name('appointment-types.disable');
        Route::get('/appointment-types/{appointmentType}/calendars', [AppointmentTypeCalendarController::class, 'edit'])
            ->name('appointment-types.calendars.edit');
        Route::get('/appointment-types/{appointmentType}/staffing', [\App\Http\Controllers\AppointmentTypeStaffingController::class, 'edit'])->name('appointment-types.staffing.edit');
        Route::post('/appointment-types/{appointmentType}/staffing', [\App\Http\Controllers\AppointmentTypeStaffingController::class, 'store'])->name('appointment-types.staffing.store');
        Route::delete('/appointment-types/{appointmentType}/staffing/{staffingRule}', [\App\Http\Controllers\AppointmentTypeStaffingController::class, 'destroy'])->name('appointment-types.staffing.destroy');
        Route::put('/appointment-types/{appointmentType}/calendars', [AppointmentTypeCalendarController::class, 'update'])
            ->name('appointment-types.calendars.update');
        Route::get('/appointment-types/{appointmentType}/questionnaire', [AppointmentQuestionController::class, 'index'])->name('appointment-types.questionnaire.index');
        Route::get('/appointment-types/{appointmentType}/questions/create', [AppointmentQuestionController::class, 'create'])->name('appointment-types.questions.create');
        Route::post('/appointment-types/{appointmentType}/questions', [AppointmentQuestionController::class, 'store'])->name('appointment-types.questions.store');
        Route::post('/appointment-types/{appointmentType}/questions/library/{reusableQuestion}/attach', [AppointmentQuestionController::class, 'attach'])->name('appointment-types.questions.attach');
        Route::get('/appointment-types/{appointmentType}/questions/{question}/edit', [AppointmentQuestionController::class, 'edit'])->name('appointment-types.questions.edit');
        Route::put('/appointment-types/{appointmentType}/questions/{question}', [AppointmentQuestionController::class, 'update'])->name('appointment-types.questions.update');
        Route::delete('/appointment-types/{appointmentType}/questions/{question}', [AppointmentQuestionController::class, 'destroy'])->name('appointment-types.questions.destroy');
        Route::resource('appointment-types', AppointmentTypeController::class)->except(['show']);
        Route::post('/appointment-types/{appointmentType}/gallery-photos', [GalleryPhotoController::class, 'storeForAppointmentType'])->name('appointment-types.gallery-photos.store');
    });
});

require __DIR__.'/staffing.php';
