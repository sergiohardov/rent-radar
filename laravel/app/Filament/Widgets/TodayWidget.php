<?php

namespace App\Filament\Widgets;

use App\Enums\DecisionStatus;
use App\Enums\FeedbackStatus;
use App\Models\Decision;
use App\Models\Feedback;
use App\Models\Listing;
use App\Services\Questions\ModelSpending;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * How many listings of the last day are left after each step, what a card costs and how often it is wrong.
 */
class TodayWidget extends StatsOverviewWidget
{
    // Above the account
    protected static ?int $sort = -10;

    // Six short queries: not worth a spinner
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected function getHeading(): string
    {
        return __('admin.today.title');
    }

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $day = now()->subDay();
        $month = now()->subDays(30);
        $cards = Decision::where('sent_at', '>=', $month)->count();
        $mistakes = Feedback::where('status', FeedbackStatus::Confirmed)->where('created_at', '>=', $month)->count();

        return [
            Stat::make(__('admin.today.found'), Listing::where('created_at', '>=', $day)->count()),
            Stat::make(__('admin.today.suited'), Decision::where('created_at', '>=', $day)->distinct()->count('listing_id')),
            Stat::make(__('admin.today.rejected'), Decision::where('created_at', '>=', $day)->where('status', DecisionStatus::Rejected)->count()),
            Stat::make(__('admin.today.sent'), Decision::where('sent_at', '>=', $day)->count()),
            Stat::make(__('admin.today.spent'), '$'.number_format(ModelSpending::today()->usd, 4))
                ->description($cards > 0 ? (string) __('admin.today.card_price', ['price' => '$'.number_format(ModelSpending::lastDays(30)->usd / $cards, 4)]) : null),
            Stat::make(__('admin.today.mistakes'), $cards > 0 ? round($mistakes / $cards * 100, 1) : '-')
                ->description(__('admin.today.mistakes_hint', ['count' => $mistakes])),
        ];
    }
}
