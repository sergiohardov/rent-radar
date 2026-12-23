<?php

namespace App\Questions;

use App\Mail\DailyLimitMail;
use App\Models\Admin;
use App\Models\Settings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/**
 * Stops the calls to the model when the day has cost too much. Ordinary work is far
 * from the limit: it is here for a mistake in the code that asks over and over.
 */
final class DailyLimit
{
    public function isReached(): bool
    {
        return ModelSpending::today()->usd >= $this->usd();
    }

    public function usd(): float
    {
        return Settings::current()->daily_limit_cents / 100;
    }

    /**
     * One letter a day to every admin, however many listings come after the limit.
     */
    public function tellAdmins(): void
    {
        // Zero is set by an admin on purpose
        if ($this->usd() <= 0) {
            return;
        }

        $midnight = Carbon::tomorrow(ModelSpending::TIMEZONE);
        if (! Cache::add('daily-limit-mail', true, $midnight)) {
            return;
        }

        foreach (Admin::pluck('email') as $email) {
            Mail::to($email)->queue(new DailyLimitMail($this->usd()));
        }
    }
}
