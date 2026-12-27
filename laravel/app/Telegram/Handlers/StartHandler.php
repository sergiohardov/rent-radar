<?php

namespace App\Telegram\Handlers;

use App\Models\Invite;
use App\Models\User;
use App\Telegram\Menu;
use App\Telegram\SampleCard;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;

class StartHandler
{
    public function __construct(
        private readonly SampleCard $sample,
    ) {}

    public function __invoke(Nutgram $bot, ?string $code = null): void
    {
        $from = $bot->user();

        if ($from === null) {
            return;
        }

        $profile = [
            'name' => trim("{$from->first_name} {$from->last_name}"),
            'username' => $from->username,
        ];

        // People inside need no invite, their name may have changed
        $user = User::firstWhere('telegram_id', $from->id);

        if ($user !== null) {
            $user->update($profile);
            // They write, so the bot is not blocked, even if the update about it was lost
            $user->markBotUnblocked();
            $bot->sendMessage(__('bot.start_again', ['name' => $from->first_name]), reply_markup: Menu::keyboard($user));

            return;
        }

        if ($code === null) {
            $bot->sendMessage(__('bot.closed'));
            $bot->sendMessage($this->sample->text(), parse_mode: ParseMode::HTML);

            return;
        }

        $user = Invite::accept($code, $from->id, $profile);

        if ($user === null) {
            $bot->sendMessage(__('bot.invite_invalid'));

            return;
        }

        $bot->sendMessage(__('bot.start'), reply_markup: Menu::keyboard($user));
    }
}
