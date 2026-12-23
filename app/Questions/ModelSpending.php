<?php

namespace App\Questions;

use App\Models\ModelCall;
use Illuminate\Support\Carbon;

/**
 * What the calls to language models have cost.
 */
final readonly class ModelSpending
{
    private const TIMEZONE = 'Europe/Kyiv';

    private function __construct(
        public float $usd,
        public int $calls,
        public int $failedCalls,
    ) {}

    /**
     * Since midnight in Kyiv.
     */
    public static function today(): self
    {
        return self::since(Carbon::today(self::TIMEZONE));
    }

    /**
     * @param  int  $days  today is one of them
     */
    public static function lastDays(int $days): self
    {
        return self::since(Carbon::today(self::TIMEZONE)->subDays($days - 1));
    }

    private static function since(Carbon $from): self
    {
        $calls = ModelCall::where('created_at', '>=', $from->utc());

        return new self(
            usd: (int) (clone $calls)->sum('cost') / 1_000_000,
            calls: (clone $calls)->count(),
            failedCalls: (clone $calls)->where('failed', true)->count(),
        );
    }
}
