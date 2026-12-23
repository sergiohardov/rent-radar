<?php

namespace App\Providers;

use App\Money\ExchangeRates;
use App\Money\NbuExchangeRates;
use App\Questions\AiListingReader;
use App\Questions\ListingReader;
use App\Telegram\CardSender;
use App\Telegram\NutgramCardSender;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ExchangeRates::class, NbuExchangeRates::class);
        $this->app->bind(ListingReader::class, AiListingReader::class);
        $this->app->singleton(CardSender::class, NutgramCardSender::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
