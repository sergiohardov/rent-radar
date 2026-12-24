<?php

namespace App\Mail;

use App\Filament\Settings\ManageSettings;
use App\Questions\DailyLimit;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class DailyLimitMail extends Mailable
{
    use Queueable;

    public function __construct(
        public readonly DailyLimit $limit,
        public readonly float $usd,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('admin.limit_mail.subject', ['app' => config('app.name')]));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.daily-limit', with: [
            'limitText' => '$'.number_format($this->usd, 2),
            'kind' => $this->limit->value,
            'url' => ManageSettings::getUrl(panel: 'admin'),
        ]);
    }
}
