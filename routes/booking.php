<?php

use App\Http\Controllers\AdmissionFormController;
use App\Http\Controllers\AutoRenewalController;
use App\Http\Controllers\BookingPageController;
use Illuminate\Support\Facades\Route;

/*
 * The salon / gym booking page: customers book themselves or join a waitlist,
 * without an account. Stateless (no session or CSRF cookie), so a shop's own
 * website can frame it; spam is held off in BookingPageController.
 */
Route::prefix('b/{token}')->where(['token' => '[A-Za-z0-9]{20,40}'])->group(function () {
    Route::get('/', [BookingPageController::class, 'show'])->middleware('throttle:60,1')->name('booking.show');
    Route::get('slots', [BookingPageController::class, 'slots'])->middleware('throttle:booking-read')->name('booking.slots');
    Route::post('book', [BookingPageController::class, 'book'])->middleware('throttle:booking')->name('booking.book');
    Route::post('waitlist', [BookingPageController::class, 'joinWaitlist'])->middleware('throttle:booking')->name('booking.join');

    Route::get('a/{appointment}', [BookingPageController::class, 'appointment'])->where('appointment', '[A-Za-z0-9]{32}')
        ->middleware('throttle:60,1')->name('booking.appointment');
    Route::post('a/{appointment}/cancel', [BookingPageController::class, 'cancel'])->where('appointment', '[A-Za-z0-9]{32}')
        ->middleware('throttle:booking')->name('booking.cancel');

    Route::get('w/{entry}', [BookingPageController::class, 'waitlist'])->where('entry', '[A-Za-z0-9]{32,40}')
        ->middleware('throttle:60,1')->name('booking.waitlist');
    Route::post('w/{entry}/book', [BookingPageController::class, 'takeOffer'])->where('entry', '[A-Za-z0-9]{32,40}')
        ->middleware('throttle:booking')->name('booking.take');
    Route::post('w/{entry}/leave', [BookingPageController::class, 'leave'])->where('entry', '[A-Za-z0-9]{32,40}')
        ->middleware('throttle:booking')->name('booking.leave');
});

/*
 * A member's automatic membership renewal through the shop's Safepay account
 * (App\Actions\AutoRenewals): their private page, the hop to Safepay's
 * checkout and back, and Safepay's signed webhooks for each connection.
 */
Route::prefix('renew/{reference}')->where(['reference' => 'ar_[A-Za-z0-9]{32}'])->group(function () {
    Route::get('/', [AutoRenewalController::class, 'show'])->middleware('throttle:60,1')->name('auto-renew.show');
    Route::get('start', [AutoRenewalController::class, 'start'])->middleware('throttle:10,1')->name('auto-renew.start');
    Route::get('done', [AutoRenewalController::class, 'done'])->middleware('throttle:60,1')->name('auto-renew.done');
});
Route::post('webhooks/payments/safepay/{connection}', [AutoRenewalController::class, 'webhook'])->whereNumber('connection')
    ->middleware('throttle:store-webhook')->name('payments.safepay.webhook');

/*
 * A school's online admission form: parents apply for their child without an
 * account, and the application lands on Enquiries. Stateless like the booking
 * page, so the school's own website can frame it.
 */
Route::prefix('admission/{token}')->where(['token' => '[A-Za-z0-9]{20,40}'])->group(function () {
    Route::get('/', [AdmissionFormController::class, 'show'])->middleware('throttle:60,1')->name('admission.show');
    Route::post('apply', [AdmissionFormController::class, 'submit'])->middleware('throttle:booking')->name('admission.apply');
});
