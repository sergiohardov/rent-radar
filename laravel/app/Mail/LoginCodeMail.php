<?php

namespace App\Mail;

use App\Services\Auth\LoginCodes;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class LoginCodeMail extends Mailable
{
    public function __construct(public readonly string $code) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('admin.mail.subject', ['app' => config('app.name')]));
    }

    public function content(): Content
    {
        return new Content(
            text: 'mail.login-code',
            with: ['minutes' => LoginCodes::LIFETIME_MINUTES],
        );
    }
}
