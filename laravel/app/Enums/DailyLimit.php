<?php

namespace App\Enums;

use App\Ai\ModelSpending;
use App\Mail\DailyLimitMail;
use App\Models\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/**
 * Stops the calls to the model when the day has cost too much. Ordinary work is far
 * from the limit: it is here for a mistake in the code that asks over and over.
 */
enum DailyLimit: string
{
    /** Questions about new listings */
    case Listings = 'listings';
    /** Descriptions of searches that people write to the bot */
    case Descriptions = 'descriptions';

    public function isReached(): bool
    {
        return ModelSpending::todayWithin($this)->usd >= $this->usd();
    }

    public function usd(?Settings $settings = null): float
    {
        return ($settings ?? Settings::current())->{$this->column()} / 100;
    }

    public function change(float $usd): void
    {
        Settings::current()->fill([$this->column() => (int) round($usd * 100)])->save();
    }

    /**
     * One letter a day, however many calls come after the limit.
     */
    public function sendLetter(): void
    {
        $settings = Settings::current();
        $email = $settings->technical_email;
        $usd = $this->usd($settings);

        // Zero is set by an admin on purpose
        if ($email === null || $usd <= 0) {
            return;
        }

        $midnight = Carbon::tomorrow(ModelSpending::TIMEZONE);
        if (! Cache::add("daily-limit-mail:{$this->value}", true, $midnight)) {
            return;
        }

        Mail::to($email)->queue(new DailyLimitMail($this, $usd));
    }

    private function column(): string
    {
        return match ($this) {
            self::Listings => 'daily_limit_cents',
            self::Descriptions => 'description_limit_cents',
        };
    }
}
