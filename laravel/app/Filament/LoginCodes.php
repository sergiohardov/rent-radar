<?php

namespace App\Filament;

use App\Mail\LoginCodeMail;
use App\Models\Admin;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * One-time codes that replace a password for admins.
 */
class LoginCodes
{
    public const int LIFETIME_MINUTES = 10;

    private const int ATTEMPTS_PER_CODE = 5;

    private const int CODES_PER_DAY = 10;

    private const int LOCK_SECONDS = 60;

    /**
     * Sends a code if the address belongs to an admin. The result is the same for
     * any address, so a stranger cannot find out who the admins are.
     *
     * @return int seconds to wait before the next code, 0 if there is no need to wait
     */
    public function send(string $email): int
    {
        $admin = Admin::firstWhere('email', $email);

        if ($wait = $this->secondsToWait($admin->email ?? $email)) {
            return $wait;
        }

        if ($admin !== null) {
            // Replacing a code must not overlap a check of the previous one.
            $lock = $this->lock($admin);
            if (! $lock->get()) {
                return 60;
            }

            try {
                $code = sprintf('%06d', random_int(0, 999_999));
                Cache::put($this->codeKey($admin), $this->hash($code), now()->addMinutes(self::LIFETIME_MINUTES));
                RateLimiter::clear($this->attemptsKey($admin));
            } finally {
                $lock->release();
            }

            // After the response: otherwise the page would answer slower for admins
            // and give them away. Not the queue: it would store the code as plain text
            defer(fn () => Mail::to($admin->email)->send(new LoginCodeMail($code)));
        }

        return 0;
    }

    /**
     * Returns the admin if the code is right. A right code works only once.
     */
    public function check(string $email, string $code): ?Admin
    {
        $admin = Admin::firstWhere('email', $email);

        if ($admin === null) {
            return null;
        }

        // Count the attempt before the check, so parallel requests cannot get extra ones
        if (RateLimiter::hit($this->attemptsKey($admin), self::LIFETIME_MINUTES * 60) > self::ATTEMPTS_PER_CODE) {
            return null;
        }

        // Only one request can read and consume the code at a time.
        $lock = $this->lock($admin);
        if (! $lock->get()) {
            return null;
        }

        try {
            $hash = Cache::get($this->codeKey($admin));

            if (! is_string($hash) || ! hash_equals($hash, $this->hash($code))) {
                return null;
            }

            return Cache::forget($this->codeKey($admin)) ? $admin : null;
        } finally {
            $lock->release();
        }
    }

    /**
     * One code a minute per address. The daily budget is shared by requests from the same IP:
     * without it five attempts a minute would add up to thousands a day.
     */
    private function secondsToWait(string $address): int
    {
        $address = hash('sha256', Str::lower($address));

        // The daily quota belongs to the requester, not everyone who knows the email.
        foreach ([60 => 1, 86400 => self::CODES_PER_DAY] as $seconds => $limit) {
            $key = "admin-login:{$seconds}:{$address}".($seconds === 60 ? '' : ':'.request()->ip());

            if (RateLimiter::hit($key, $seconds) > $limit) {
                return max(1, RateLimiter::availableIn($key));
            }
        }

        return 0;
    }

    /**
     * There are only a million codes, so a plain hash is easy to reverse. This one needs APP_KEY.
     */
    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, config()->string('app.key'));
    }

    private function lock(Admin $admin): Lock
    {
        return Cache::lock($this->codeKey($admin).':lock', self::LOCK_SECONDS);
    }

    private function codeKey(Admin $admin): string
    {
        return "admin-login:code:{$admin->id}";
    }

    private function attemptsKey(Admin $admin): string
    {
        return "admin-login:attempts:{$admin->id}";
    }
}
