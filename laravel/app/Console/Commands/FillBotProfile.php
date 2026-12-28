<?php

namespace App\Console\Commands;

use App\Models\City;
use App\Services\Logging\MaskSecrets;
use App\Telegram\BotAccount;
use Illuminate\Console\Command;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Command\BotCommand;
use SergiX44\Nutgram\Telegram\Types\Input\InputProfilePhotoStatic;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use Throwable;

/**
 * Run by hand for a new bot, and when its texts, its logo or the cities have changed. Safe to run again.
 */
class FillBotProfile extends Command
{
    protected $signature = 'telegram:profile';

    protected $description = 'Give the bot its logo, the texts people see before they start and its commands';

    public function handle(BotAccount $account): int
    {
        if (blank($account->token())) {
            $this->error('There is no bot yet, set it in the admin panel.');

            return self::FAILURE;
        }

        $cities = City::searchable()->orderBy('name')->pluck('name')->implode(', ');
        $commands = collect((array) __('bot.profile.commands'))
            ->map(fn (string $does, string $command) => new BotCommand($command, $does))
            ->values()->all();

        try {
            $bot = app(Nutgram::class);
            $bot->setMyShortDescription(__('bot.profile.about'));
            $bot->setMyDescription(__('bot.profile.description', ['cities' => $cities]));
            $bot->setMyCommands($commands);
            // setMyProfilePhoto() of Nutgram 5.0.8 sends the name of the file without the file
            $bot->sendRequest('setMyProfilePhoto', ['photo' => new InputProfilePhotoStatic(InputFile::make(resource_path('images/bot-avatar.jpg')))]);
        } catch (Throwable $e) {
            // The address of a request has the token in it
            $this->error(MaskSecrets::in($e->getMessage()));

            return self::FAILURE;
        }

        $this->info("@{$account->username()} has its profile. Cities: {$cities}");

        return self::SUCCESS;
    }
}
