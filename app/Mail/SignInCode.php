<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The 6-digit code for signing in by email. Sent immediately, never queued. */
class SignInCode extends Mailable
{
    public function __construct(public string $code, public int $minutes, public string $name) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Your Navesta sign-in code: {$this->code}");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.sign-in-code', text: 'mail.sign-in-code-text');
    }
}
