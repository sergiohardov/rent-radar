<?php

namespace App\Mail;

use App\Filament\Resources\Feeds\FeedResource;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class HealthMail extends Mailable
{
    use Queueable;

    /**
     * @param  list<string>  $troubles
     */
    public function __construct(
        public readonly array $troubles,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('admin.health_mail.subject', ['app' => config('app.name')]));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.health', with: ['url' => FeedResource::getUrl(panel: 'admin')]);
    }
}
