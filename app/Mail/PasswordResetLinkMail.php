<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Sent immediately (not queued) so Forgot Password can fall back to the Dean/Admin queue on failure. */
class PasswordResetLinkMail extends Mailable
{
    public function __construct(public string $resetUrl, public string $recipientName, public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '[SITE DocuDrive] Reset your password');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.password-reset', text: 'emails.text.password-reset');
    }
}
