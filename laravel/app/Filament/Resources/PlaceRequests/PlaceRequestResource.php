<?php

namespace App\Filament\Resources\PlaceRequests;

use App\Filament\Resources\PlaceRequests\Pages\ListPlaceRequests;
use App\Filament\Resources\Places\PlaceResource;
use App\Models\Place;
use App\Models\PlaceRequest;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Places the bot does not know and people have asked to add. They come from the bot, an admin
 * adds the place, points to one that is there under another name, or declines.
 */
class PlaceRequestResource extends Resource
{
    protected static ?string $model = PlaceRequest::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftEllipsis;

    protected static ?int $navigationSort = 75;

    private const FOUND_AT_ONCE = 20;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('place')->withCount('users'))
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading(__('admin.place_requests.none'))
            ->emptyStateDescription(__('admin.place_requests.none_hint'))
            ->columns([
                TextColumn::make('mention')
                    ->label(__('admin.place_requests.mention'))
                    ->description(fn (PlaceRequest $record): string => PlaceResource::kinds()[$record->kind->value] ?? $record->kind->value)
                    ->wrap(),
                TextColumn::make('users_count')
                    ->label(__('admin.place_requests.users'))
                    // When the first of them has asked
                    ->description(fn (PlaceRequest $record): ?string => $record->created_at?->timezone(FilamentTimezone::get())->format('d.m.Y'))
                    ->sortable(),
                TextColumn::make('answer')
                    ->label(__('admin.place_requests.answer'))
                    ->state(fn (PlaceRequest $record): ?string => match (true) {
                        $record->place !== null => $record->place->name,
                        $record->closed_at !== null => (string) __('admin.place_requests.declined'),
                        default => null,
                    })
                    // Not a badge: a long name would not wrap and push the buttons out
                    ->color(fn (PlaceRequest $record): string => $record->place !== null ? 'success' : 'gray')
                    ->placeholder('-')
                    ->wrap(),
            ])
            ->filters([
                Filter::make('open')
                    ->label(__('admin.place_requests.only_open'))
                    ->query(fn (Builder $query): Builder => $query->whereNull('closed_at'))
                    ->default(),
            ])
            ->recordActions([
                Action::make('add')
                    ->label(__('admin.place_requests.add'))
                    ->icon(Heroicon::Plus)
                    ->modalHeading(__('admin.places.add'))
                    ->modalSubmitActionLabel(__('admin.places.save_new'))
                    ->modalWidth(Width::Large)
                    ->schema(PlaceResource::newPlaceFields())
                    ->fillForm(fn (PlaceRequest $record): array => [
                        'city_id' => $record->city_id,
                        'kind' => $record->kind->value,
                        'name' => $record->mention,
                        'names' => [],
                    ])
                    ->visible(self::isOpen(...))
                    ->action(fn (PlaceRequest $record, array $data) => $record->closeWith(PlaceResource::add($data))),
                Action::make('link')
                    ->label(__('admin.place_requests.link'))
                    ->icon(Heroicon::Link)
                    ->modalHeading(fn (PlaceRequest $record): string => $record->mention)
                    ->modalSubmitActionLabel(__('admin.places.save'))
                    ->modalWidth(Width::Large)
                    ->schema([
                        Select::make('place_id')
                            ->label(__('admin.place_requests.place'))
                            ->helperText(__('admin.place_requests.place_hint'))
                            ->required()
                            ->searchable()
                            ->searchPrompt(__('admin.places.search'))
                            ->getSearchResultsUsing(fn (string $search, PlaceRequest $record): array => $record->city->places()
                                ->named($search)
                                ->whereNull('hidden_at')
                                ->orderBy('name')
                                ->limit(self::FOUND_AT_ONCE)
                                ->pluck('name', 'id')
                                ->all())
                            ->getOptionLabelUsing(fn (int|string $value): ?string => Place::whereKey($value)->value('name')),
                    ])
                    ->visible(self::isOpen(...))
                    ->action(fn (PlaceRequest $record, array $data) => $record->closeWith($record->city->places()->whereKey($data['place_id'])->firstOrFail())),
                Action::make('decline')
                    ->label(__('admin.place_requests.decline'))
                    ->icon(Heroicon::XMark)
                    ->color('danger')
                    // Three buttons with words do not fit next to an answer
                    ->iconButton()
                    ->tooltip(__('admin.place_requests.decline'))
                    ->requiresConfirmation()
                    ->modalHeading(fn (PlaceRequest $record): string => __('admin.place_requests.decline').": {$record->mention}")
                    ->modalDescription(__('admin.place_requests.decline_hint'))
                    ->visible(self::isOpen(...))
                    ->action(fn (PlaceRequest $record) => $record->decline()),
            ]);
    }

    /**
     * How many wait for an answer.
     */
    public static function getNavigationBadge(): ?string
    {
        return (string) PlaceRequest::open()->count() ?: null;
    }

    public static function getPages(): array
    {
        return ['index' => ListPlaceRequests::route('/')];
    }

    public static function getModelLabel(): string
    {
        return __('admin.place_requests.one');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.place_requests.many');
    }

    private static function isOpen(PlaceRequest $record): bool
    {
        return $record->closed_at === null;
    }
}
