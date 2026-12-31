<?php

namespace App\Contracts;

use App\Exceptions\BotBlocked;
use App\Exceptions\TelegramDown;
use App\Exceptions\TooManyMessages;
use App\Models\Decision;

interface CardSender
{
    /**
     * Sends the listing to the owner of the search.
     *
     * @return int the id of the message in the person's chat
     *
     * @throws BotBlocked there is no one to write to
     * @throws TooManyMessages it has to wait
     * @throws TelegramDown it has to wait until Telegram works again
     */
    public function send(Decision $decision): int;
}
