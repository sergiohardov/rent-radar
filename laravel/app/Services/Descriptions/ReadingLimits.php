<?php

namespace App\Services\Descriptions;

use App\Enums\DailyLimit;
use App\Enums\DraftOutcome;
use App\Models\User;
use App\Services\Questions\ModelSpending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;

/**
 * How often the model reads what a person writes. The searches themselves do not depend on it.
 */
final class ReadingLimits
{
    /** A search takes a few: the description and the corrections */
    public const PER_DAY = 20;

    /** Messages about something else, one after another */
    private const OFF_TOPIC = 3;

    /** From the first of them */
    private const OFF_TOPIC_SECONDS = 3600;

    /**
     * @return DraftOutcome|null why the message will not be read, null when it will
     */
    public function refusal(User $user): ?DraftOutcome
    {
        if (RateLimiter::tooManyAttempts($this->offTopicKey($user), self::OFF_TOPIC)) {
            return DraftOutcome::OffTopic;
        }

        // Failed calls are our fault, not a try of the person
        $today = $user->modelCalls()
            ->where('failed', false)
            ->where('created_at', '>=', Carbon::today(ModelSpending::TIMEZONE)->utc())
            ->count();
        if ($today >= self::PER_DAY) {
            return DraftOutcome::NoTriesLeft;
        }

        if (DailyLimit::Descriptions->isReached()) {
            DailyLimit::Descriptions->sendLetter();

            return DraftOutcome::ClosedToday;
        }

        return null;
    }

    public function countOffTopic(User $user): void
    {
        RateLimiter::hit($this->offTopicKey($user), self::OFF_TOPIC_SECONDS);
    }

    public function forgetOffTopic(User $user): void
    {
        RateLimiter::clear($this->offTopicKey($user));
    }

    private function offTopicKey(User $user): string
    {
        return "off-topic:{$user->id}";
    }
}
