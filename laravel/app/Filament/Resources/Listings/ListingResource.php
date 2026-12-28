<?php

namespace App\Filament\Resources\Listings;

use App\Enums\Condition;
use App\Enums\DecisionStatus;
use App\Enums\SourceName;
use App\Filament\Resources\Listings\Pages\ListListings;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Services\Matching\Verdicts;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the bot has found and what became of it: to whom a listing has come, and why not to the rest.
 */
class ListingResource extends Resource
{
    protected static ?string $model = Listing::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHomeModern;

    protected static ?int $navigationSort = 55;

    public static function table(Table $table): Table
    {
        $sent = fn (Builder $decisions): Builder => $decisions->whereNotNull('sent_at');
        $rejected = fn (Builder $decisions): Builder => $decisions->where('status', DecisionStatus::Rejected);

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                // The answer of the site is long, and the list does not need it
                ->select(['id', 'status', 'last_checked_at', 'source', 'url', 'city_id', 'address', 'price', 'currency', 'rooms', 'floor', 'floors_total', 'area', 'created_at'])
                ->withCount(['decisions as sent' => $sent, 'decisions as rejected' => $rejected]))
            ->recordAction('why')
            ->defaultSort('id', 'desc')
            ->emptyStateHeading(__('admin.listings.none'))
            ->emptyStateDescription(__('admin.listings.none_hint'))
            ->columns([
                TextColumn::make('flat')
                    ->label(__('admin.listings.flat'))
                    ->state(self::flat(...))
                    ->description(fn (Listing $record): ?string => $record->address)
                    ->wrap(),
                TextColumn::make('site')
                    ->label(__('admin.listings.site'))
                    ->state(fn (Listing $record): string => $record->siteName())
                    ->url(fn (Listing $record): string => $record->url, shouldOpenInNewTab: true)
                    ->color('primary')
                    // Where the link leads and where the bot has found it may be two sites
                    ->description(fn (Listing $record): ?string => $record->siteName() !== $record->source->label()
                        ? (string) __('admin.listings.through', ['site' => $record->source->label()])
                        : null),
                TextColumn::make('status')->label(__('admin.listings.state'))
                    ->formatStateUsing(fn (string $state): string => __('admin.listings.states.'.$state))->badge(),
                TextColumn::make('created_at')
                    ->label(__('admin.listings.found'))
                    ->dateTime('d.m H:i'),
                TextColumn::make('result')
                    ->label(__('admin.listings.result'))
                    ->state(fn (Listing $record): array => array_filter([
                        $record->getAttribute('sent') > 0 ? __('admin.listings.cards', ['count' => $record->getAttribute('sent')]) : null,
                        $record->getAttribute('rejected') > 0 ? __('admin.listings.rejected', ['count' => $record->getAttribute('rejected')]) : null,
                    ]))
                    ->badge()
                    ->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('source')
                    ->label(__('admin.listings.site'))
                    ->options(array_map(fn (SourceName $source): string => $source->label(), array_column(SourceName::cases(), null, 'value'))),
                SelectFilter::make('result')
                    ->label(__('admin.listings.result'))
                    ->options([
                        'sent' => __('admin.listings.filters.sent'),
                        'rejected' => __('admin.listings.filters.rejected'),
                        'nobody' => __('admin.listings.filters.nobody'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'sent' => $query->whereHas('decisions', $sent),
                        'rejected' => $query->whereHas('decisions', $rejected),
                        'nobody' => $query->whereDoesntHave('decisions'),
                        default => $query,
                    }),
            ])
            ->recordActions([
                Action::make('why')
                    ->label(__('admin.listings.why'))
                    ->icon(Heroicon::QuestionMarkCircle)
                    ->slideOver()
                    ->modalHeading(fn (Listing $record): string => self::flat($record) ?: $record->siteName())
                    ->modalDescription(__('admin.listings.why_hint'))
                    ->modalWidth(Width::TwoExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('admin.feedback.close'))
                    ->schema(function (Listing $record): array {
                        $listing = Listing::with('answers.criterion')->findOrFail($record->id);

                        return [
                            ImageEntry::make('photos')->hiddenLabel()->state(array_slice($listing->photo_urls, 0, 6))->imageHeight(100)->wrap(),
                            TextEntry::make('address')->label(__('admin.listings.location'))->state($listing->address),
                            TextEntry::make('last_checked_at')->label(__('admin.listings.checked'))->dateTime('d.m.Y H:i'),
                            // Everything the model has read: a quote may be from any of it
                            TextEntry::make('title')->label(__('admin.listings.title'))->state($listing->title)->visible(filled($listing->title)),
                            TextEntry::make('description')->label(__('admin.listings.description'))->state($listing->description),
                            TextEntry::make('details')->label(__('admin.listings.details'))->listWithLineBreaks()->state($listing->details)->visible($listing->details !== []),
                            TextEntry::make('answers')->label(__('admin.listings.answers'))->listWithLineBreaks()
                                ->state($listing->answers->map(fn (ListingAnswer $answer): string => "{$answer->criterion->question} ".__("admin.feedback.is.{$answer->answer->value}")
                                    .($answer->quote !== null ? " «{$answer->quote}»" : ''))->all()),
                            TextEntry::make('verdicts')
                                ->label(__('admin.listings.why'))
                                ->state(self::verdicts($listing) ?: [__('admin.listings.no_searches')])
                                ->listWithLineBreaks(),
                        ];
                    }),
            ]);
    }

    /**
     * "12 000 грн · 2 кімн. · 50 м² · 5/9 пов."
     */
    private static function flat(Listing $listing): string
    {
        return implode(' · ', array_filter([
            $listing->price !== null ? number_format($listing->price, thousands_separator: ' ').' '.$listing->currency?->sign() : null,
            $listing->rooms !== null ? (string) __('admin.listings.rooms', ['count' => $listing->rooms]) : null,
            $listing->area !== null ? "{$listing->area} м²" : null,
            $listing->floor !== null ? (string) __('admin.listings.floor', ['floor' => $listing->floor, 'total' => $listing->floors_total ?? '?']) : null,
        ]));
    }

    /**
     * "Олена: не підійшло: ціна, місце", a line for every search in the city.
     *
     * @return list<string>
     */
    private static function verdicts(Listing $listing): array
    {
        return array_map(
            fn (array $verdict): string => "{$verdict['search']->user->name}: ".self::verdict($listing, $verdict['decision'], $verdict['failed']),
            app(Verdicts::class)->of($listing),
        );
    }

    /**
     * @param  list<Condition>  $failed
     */
    private static function verdict(Listing $listing, ?Decision $decision, array $failed): string
    {
        return match (true) {
            $decision?->sent_at !== null => __('admin.listings.verdicts.sent', ['time' => $decision->sent_at->timezone(FilamentTimezone::get())->format('d.m H:i')]),
            $decision?->status === DecisionStatus::Rejected => __('admin.listings.verdicts.rejected', ['reason' => $decision->reason]),
            $decision !== null => __('admin.listings.verdicts.waiting'),
            // Only its number is known, so the conditions have nothing to look at
            $listing->status === 'pending' => __('admin.listings.verdicts.unread'),
            $failed !== [] => __('admin.listings.verdicts.failed', [
                'conditions' => implode(', ', array_map(fn (Condition $condition): string => __("admin.listings.conditions.{$condition->value}"), $failed)),
            ]),
            $listing->status === 'inactive' => __('admin.listings.verdicts.withdrawn'),
            $listing->status === 'active' => __('admin.listings.verdicts.more'),
            default => __('admin.listings.verdicts.copy'),
        };
    }

    public static function getPages(): array
    {
        return ['index' => ListListings::route('/')];
    }

    public static function getModelLabel(): string
    {
        return __('admin.listings.one');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.listings.many');
    }
}
