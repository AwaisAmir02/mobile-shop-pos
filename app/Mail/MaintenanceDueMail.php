<?php

namespace App\Mail;

use App\Models\Shop;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Maintenance due now or soon (maintenance:reminders). The list is a
 * snapshot, so the queue worker never reads shop-scoped schedules.
 */
class MaintenanceDueMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** @param  list<array{machine: string, task: string, when: string, now: bool}>  $tasks */
    public function __construct(public Shop $shop, public array $tasks) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: count($this->tasks) === 1
            ? $this->tasks[0]['task'].' on '.$this->tasks[0]['machine'].' is due'
            : count($this->tasks).' maintenance tasks are due');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.maintenance-due');
    }
}
