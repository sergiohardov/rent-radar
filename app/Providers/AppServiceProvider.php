<?php

namespace App\Providers;

use App\Descriptions\AiDescriptionReader;
use App\Descriptions\DescriptionReader;
use App\Money\ExchangeRates;
use App\Money\NbuExchangeRates;
use App\Questions\AiListingReader;
use App\Questions\ListingReader;
use App\Telegram\BotAccount;
use App\Telegram\CardSender;
use App\Telegram\NutgramCardSender;
use Illuminate\Support\ServiceProvider;
use SergiX44\Nutgram\Nutgram;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ExchangeRates::class, NbuExchangeRates::class);
        $this->app->bind(ListingReader::class, AiListingReader::class);
        $this->app->bind(DescriptionReader::class, AiDescriptionReader::class);
        $this->app->singleton(CardSender::class, NutgramCardSender::class);

        // Nutgram takes its bot from the config when it is first needed
        $this->app->beforeResolving(Nutgram::class, function () {
            $bot = app(BotAccount::class);
            config(['nutgram.token' => $bot->token(), 'nutgram.config.bot_name' => $bot->username()]);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
