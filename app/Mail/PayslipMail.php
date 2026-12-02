<?php

namespace App\Mail;

use App\Models\Payslip;
use App\Services\PayslipPdfService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A shop's payslip to its own employee: the first mail that goes from a shop
 * rather than from HisabOKitab to an owner. So it carries the shop's name
 * (and logo when the shop has Branding on) and its own layout, never the
 * system layout the HisabOKitab-to-owner mails share. The address stays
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
            'logo' => $this->logo(),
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

    /**
     * The shop's logo as bytes for an inline (cid:) image, which mail apps
     * show without "load remote images". Only while Branding is on, like
     * every other place the logo appears.
     *
     * @return array{data: string, mime: string, uri: string}|null
     */
    protected function logo(): ?array
    {
        $shop = $this->payslip->shop;
        $uri = $shop->branding_enabled ? $shop->logoDataUri() : null;

        if ($uri === null || ! preg_match('/^data:([^;]+);base64,(.+)$/s', $uri, $m)) {
            return null;
        }

        return ['data' => (string) base64_decode($m[2]), 'mime' => $m[1], 'uri' => $uri];
    }
}
