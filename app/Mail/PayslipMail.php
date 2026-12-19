<?php

namespace App\Mail;

use App\Models\Payslip;
use App\Services\PayslipPdfService;
use App\Support\EmailBrand;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A shop's payslip to its own employee: the one mail that goes from a shop
 * rather than from HisabOKitab. So it carries the shop's name (and logo when
 * the shop has Branding on) and the shop layout, never the system layout the
 * HisabOKitab-to-owner mails share. The address stays
 * HisabOKitab's own, so no shop needs its own mail setup; replies go to
 * the owner.
 */
class PayslipMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Payslip $payslip, public ?string $ownerEmail)
    {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $shopName = $this->payslip->shop->invoiceDisplayName();

        return new Envelope(
            from: new Address(config('mail.from.address'), $shopName.' via '.config('branding.name')),
            replyTo: $this->ownerEmail ? [new Address($this->ownerEmail, $shopName)] : [],
            subject: 'Your payslip from '.$shopName.' for '.$this->payslip->period->format('F Y'),
        );
    }

    public function content(): Content
    {
        $shop = $this->payslip->shop;

        return new Content(view: 'emails.payslip', with: [
            'payslip' => $this->payslip,
            'shop' => $shop,
            'shopName' => $shop->invoiceDisplayName(),
            'logo' => EmailBrand::shopLogo($shop),
            'canReply' => $this->ownerEmail !== null,
        ]);
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => app(PayslipPdfService::class)->render($this->payslip), $this->payslip->number().'.pdf')
                ->withMime('application/pdf'),
        ];
    }
}
