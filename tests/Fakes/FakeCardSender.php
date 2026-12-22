<?php

namespace Tests\Fakes;

use App\Models\Decision;
use App\Telegram\CardSender;
use RuntimeException;

/**
 * Remembers the cards instead of sending them. It may fail the given number of times first.
 */
final class FakeCardSender implements CardSender
{
    /** @var list<int> ids of the decisions */
    public array $sent = [];

    public function __construct(
        private int $failures = 0,
    ) {}

    public function send(Decision $decision): int
    {
        if ($this->failures > 0) {
            $this->failures--;

            throw new RuntimeException('Telegram is down');
        }

        $this->sent[] = $decision->id;

        return 1000 + count($this->sent);
    }
}
