<?php

namespace App\Services\Auth;

use App\Mail\LoginCodeMail;
use App\Models\Admin;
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

    /**
     * Sends a code if the address belongs to an admin. The result is the same for
     * any address, so a stranger cannot find out who the admins are.
     *
     * @return int seconds to wait before the next code, 0 if there is no need to wait
     */
    public function send(string $email): int
    {
        $admin = $this->findAdmin($email);

        if ($wait = $this->secondsToWait($admin->email ?? $email)) {
            return $wait;
        }

        if ($admin !== null) {
            $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

            Cache::put($this->codeKey($admin), $this->hash($code), now()->addMinutes(self::LIFETIME_MINUTES));
            RateLimiter::clear($this->attemptsKey($admin));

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
        $admin = $this->findAdmin($email);

        if ($admin === null) {
            return null;
        }

        // Count the attempt before the check, so parallel requests cannot get extra ones
        if (RateLimiter::hit($this->attemptsKey($admin), self::LIFETIME_MINUTES * 60) > self::ATTEMPTS_PER_CODE) {
            return null;
        }

        $hash = Cache::get($this->codeKey($admin));

        if (! is_string($hash) || ! hash_equals($hash, $this->hash($code))) {
            return null;
        }

        Cache::forget($this->codeKey($admin));

        return $admin;
    }

    /**
     * One code a minute protects the mailbox. The daily limit stops slow guessing:
     * without it five attempts a minute would add up to thousands a day.
     */
    private function secondsToWait(string $address): int
    {
        $address = Str::lower($address);

        foreach (['minute' => [1, 60], 'day' => [self::CODES_PER_DAY, 86400]] as $period => [$limit, $seconds]) {
            $key = "admin-login:{$period}:{$address}";

            if (RateLimiter::hit($key, $seconds) > $limit) {
                return max(1, RateLimiter::availableIn($key));
            }
        }

        return 0;
    }

    private function findAdmin(string $email): ?Admin
    {
        return Admin::firstWhere('email', $email);
    }

    /**
     * There are only a million codes, so a plain hash is easy to reverse. This one needs APP_KEY.
     */
    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, config()->string('app.key'));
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
