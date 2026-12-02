<?php

namespace App\Actions;

use App\Mail\PayslipMail;
use App\Models\Payslip;
use App\Support\PhoneNumber;
use App\Support\ShopOwnerEmail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Getting a paid payslip to the employee it belongs to. The owner picks the
 * channel each time:
 *
 *  - email(): the payslip PDF attached, sent from HisabOKitab's own address
 *    under the shop's name, with replies going to the owner;
 *  - whatsappLink(): a wa.me link with the month and net pay, sent by hand
 *    from the owner's own phone (a wa.me link can't carry a file).
 *
 * Works the same for every shop: Branding only changes the name and logo
 * the employee sees, never whether a payslip can be sent.
 */
class PayslipDelivery
{
    /** Emails one shop may send this way in a day, so the address can't be used to spam. */
    public const DAILY_EMAILS_PER_SHOP = 200;

    /** Where the payslip can be emailed, or null when the employee has no usable address. */
    public static function emailTo(Payslip $payslip): ?string
    {
        $email = $payslip->employee?->email;

        return filled($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    public static function canSend(Payslip $payslip): bool
    {
        return $payslip->isPaid();
    }

    /** Queues the email. Returns the address it goes to. */
    public static function email(Payslip $payslip): string
    {
        $payslip->loadMissing(['employee', 'shop']);

        if (! self::canSend($payslip)) {
            throw ValidationException::withMessages(['payslip' => 'Only a paid payslip can be sent.']);
        }

        if (! ($to = self::emailTo($payslip))) {
            throw ValidationException::withMessages(['payslip' => $payslip->employee_name.' has no email address. Add one on the Employees screen.']);
        }

        $key = 'payslip-email:'.$payslip->shop_id;

        if (RateLimiter::tooManyAttempts($key, self::DAILY_EMAILS_PER_SHOP)) {
            throw ValidationException::withMessages(['payslip' => 'Too many payslip emails today. Please try again tomorrow, or send it on WhatsApp.']);
        }

        RateLimiter::hit($key, 86400);

        Mail::to($to)->queue(new PayslipMail($payslip, ShopOwnerEmail::for($payslip->shop)));

        return $to;
    }

    public static function whatsappText(Payslip $payslip): string
    {
        $payslip->loadMissing('shop');

        return 'Assalam o Alaikum '.$payslip->employee_name.', your payslip for '.$payslip->period->format('F Y')
            .' from '.$payslip->shop->invoiceDisplayName().': net pay Rs '.number_format((float) $payslip->net_pay, 0)
            .($payslip->paid_on ? ', paid on '.$payslip->paid_on->format('d M Y') : '').'. Thank you!';
    }

    /** A wa.me link with the payslip's summary, or null when it can't be sent or the employee's number isn't usable. */
    public static function whatsappLink(Payslip $payslip): ?string
    {
        if (! self::canSend($payslip)) {
            return null;
        }

        $number = PhoneNumber::normalize((string) $payslip->employee?->phone);

        return $number === null ? null : 'https://wa.me/'.$number.'?text='.rawurlencode(self::whatsappText($payslip));
    }
}
