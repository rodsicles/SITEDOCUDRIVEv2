<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Sent immediately (not queued) so the profile can tell the user whether it went out. */
class EmailConfirmationMail extends Mailable
{
    public function __construct(public string $confirmUrl, public string $recipientName) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '[SITE DocuDrive] Confirm your email address');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.confirm-email', text: 'emails.text.confirm-email');
    }
}
