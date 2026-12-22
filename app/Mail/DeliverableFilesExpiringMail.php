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
 * Closed projects whose files are about to be removed (deliverables:clean).
 * The list is a snapshot, so the queue worker never reads shop-scoped projects.
 */
class DeliverableFilesExpiringMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** @param  list<array{name: string, files: int, on: string}>  $projects */
    public function __construct(public Shop $shop, public array $projects) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: count($this->projects) === 1
            ? 'Files on '.$this->projects[0]['name'].' will be removed on '.$this->projects[0]['on']
            : 'Files on '.count($this->projects).' closed projects will be removed soon');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.deliverable-files-expiring');
    }
}
