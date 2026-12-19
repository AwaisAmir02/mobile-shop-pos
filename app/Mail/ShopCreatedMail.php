<?php

namespace App\Mail;

use App\Models\Shop;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Gives the owner of a shop HisabOKitab created for them (admin Create Shop)
 * the login a Super Admin set up. It carries the password, so it is sent
 * straight away and never queued: a queued mail would keep the password in
 * the jobs table.
 */
class ShopCreatedMail extends Mailable
{
    public function __construct(public Shop $shop, public User $owner, public string $password) {}

    /** What they type in the login box: the email, or the mobile number for a mobile login. */
    public function loginWith(): string
    {
        return $this->owner->phone ? PhoneNumber::display($this->owner->phone) : (string) $this->owner->email;
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your '.config('branding.name').' account for '.$this->shop->name);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.shop-created', with: [
            'plan' => $this->shop->plan,
            'loginWith' => $this->loginWith(),
        ]);
    }
}
