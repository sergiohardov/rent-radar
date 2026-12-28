<?php

namespace App\Filament\Resources\Feeds;

use App\Filament\Resources\Feeds\Pages\ListFeeds;
use App\Models\Feed;
use App\Models\Listing;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;

/**
 * The sites the bot reads, each in each city: whether it works, how often, and turning it off.
 * New ones come from CitySeeder: an admin would not know how a site names a city.
 */
class FeedResource extends Resource
{
    protected static ?string $model = Feed::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static ?int $navigationSort = 80;

    public static function table(Table $table): Table
    {
        $activeListings = Listing::where('status', 'active')
            ->selectRaw('source AS listing_source, city_id AS listing_city_id, COUNT(*) AS active_count, MIN(last_checked_at) AS oldest')
            ->groupBy('source', 'city_id');

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('city')
                ->leftJoinSub($activeListings, 'listing_stats', fn (JoinClause $join): JoinClause => $join
                    ->on('feeds.source', '=', 'listing_stats.listing_source')
                    ->on('feeds.city_id', '=', 'listing_stats.listing_city_id'))
                ->select('feeds.*')
                ->selectRaw('COALESCE(listing_stats.active_count, 0) AS active_count, listing_stats.oldest AS oldest')
                ->withCasts(['active_count' => 'integer']))
            ->defaultSort('city_id')
            ->paginated(false)
            ->defaultGroup(Group::make('source')->label(__('admin.feeds.source'))->collapsible()
                ->getTitleFromRecordUsing(fn (Feed $record): string => $record->source->label()))
            ->groupingSettingsHidden()
            ->columns([
                TextColumn::make('city.name')->label(__('admin.feeds.city')),
                TextColumn::make('active_count')->label(__('admin.feeds.active')),
                TextColumn::make('oldest')->label(__('admin.feeds.oldest'))->wrapHeader()
                    ->dateTime('d.m H:i')->placeholder('—'),
                ToggleColumn::make('enabled')
                    ->label(__('admin.feeds.enabled')),
                TextColumn::make('interval_minutes')
                    ->label(__('admin.feeds.interval')),
                TextColumn::make('last_success_at')
                    ->label(__('admin.feeds.last_success'))
                    ->wrapHeader()
                    ->dateTime('d.m H:i')
                    ->placeholder(__('admin.feeds.never')),
                TextColumn::make('failures')
                    ->label(__('admin.feeds.failures'))
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'danger' : 'gray')
                    ->tooltip(self::error(...))
                    // Not in columns of their own: empty almost always, they push the buttons out of the table
                    ->description(self::trouble(...))
                    ->wrap(),
            ])
            ->recordActions([
                Action::make('poll')
                    ->label(__('admin.feeds.poll'))
                    ->icon(Heroicon::ArrowPath)
                    // Two buttons with words do not fit on a laptop
                    ->iconButton()
                    ->tooltip(__('admin.feeds.poll_hint'))
                    ->visible(fn (Feed $record): bool => $record->enabled)
                    ->action(fn (Feed $record) => $record->forceFill(['next_poll_at' => null])->save())
                    ->successNotificationTitle(__('admin.feeds.poll_done')),
                EditAction::make()
                    ->label(__('admin.feeds.edit'))
                    ->icon(Heroicon::Clock)
                    ->modalHeading(fn (Feed $record): string => "{$record->source->label()}, {$record->city->name}")
                    ->modalSubmitActionLabel(__('admin.feeds.save'))
                    ->modalWidth(Width::Medium)
                    ->schema([
                        TextInput::make('interval_minutes')
                            ->label(__('admin.feeds.interval'))
                            ->helperText(__('admin.feeds.interval_hint'))
                            ->integer()
                            ->required()
                            ->minValue(1)
                            ->maxValue(1440),
                    ]),
            ]);
    }

    /**
     * The last error stays after the site works again, but then it is of no interest.
     */
    private static function error(Feed $record): ?string
    {
        return $record->failures > 0 || $record->paused_until?->isFuture() ? $record->last_error : null;
    }

    /**
     * "Пауза до 26.12 12:30. RequestException: 403"
     */
    private static function trouble(Feed $record): ?string
    {
        return implode('. ', array_filter([
            $record->paused_until?->isFuture()
                ? (string) __('admin.feeds.pause', ['time' => $record->paused_until->timezone(FilamentTimezone::get())->format('d.m H:i')])
                : null,
            Str::limit((string) self::error($record), 80),
        ])) ?: null;
    }

    /**
     * How many sites do not answer.
     */
    public static function getNavigationBadge(): ?string
    {
        return (string) Feed::where('enabled', true)
            ->where(fn (Builder $query) => $query->where('failures', '>', 0)->orWhere('paused_until', '>', now()))
            ->count() ?: null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function getPages(): array
    {
        return ['index' => ListFeeds::route('/')];
    }

    public static function getModelLabel(): string
    {
        return __('admin.feeds.one');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.feeds.many');
    }
}
