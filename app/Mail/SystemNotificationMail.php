<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Email copy of a major in-app notification. Queued and sent only after the DB commit. */
class SystemNotificationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $heading,
        public string $body,
        public ?string $actionUrl = null,
        public ?string $recipientName = null,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: '[SITE DocuDrive] '.$this->heading);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.notification', text: 'emails.text.notification');
    }
}
