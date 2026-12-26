<?php

namespace App\Filament\Resources\Places;

use App\Models\City;
use App\Models\Place;
use App\Places\FindPlaces;
use App\Places\PlaceKind;
use App\Places\PlaceName;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The directory of places. The imports fill it, here an admin corrects what the map and the
 * sites do not know. A place is not deleted: the next import would bring it back.
 */
class PlaceResource extends Resource
{
    protected static ?string $model = Place::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static ?int $navigationSort = 70;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Select::make('city_id')
                ->label(__('admin.places.city'))
                ->options(fn (): array => City::orderBy('name')->pluck('name', 'id')->all())
                ->default(fn (): ?int => City::orderBy('id')->value('id'))
                ->selectablePlaceholder(false)
                ->required()
                ->visibleOn('create'),
            Select::make('kind')
                ->label(__('admin.places.kind'))
                ->options(self::kinds())
                ->default(PlaceKind::Street->value)
                ->selectablePlaceholder(false)
                ->required()
                ->live()
                ->visibleOn('create'),
            TextInput::make('name')
                ->label(__('admin.places.name'))
                ->helperText(__('admin.places.name_hint'))
                ->required()
                ->maxLength(255)
                ->rules([
                    self::isName(...),
                    fn (Get $get): Closure => function (string $attribute, string $value, Closure $fail) use ($get): void {
                        if (Place::where(['city_id' => $get('city_id'), 'kind' => $get('kind'), 'name' => trim($value)])->exists()) {
                            $fail(__('admin.places.exists'));
                        }
                    },
                ])
                ->visibleOn('create'),
            TagsInput::make('names')
                ->label(__('admin.places.other_names'))
                ->placeholder(__('admin.places.other_names_add'))
                ->helperText(__('admin.places.other_names_hint'))
                ->nestedRecursiveRules(['max:255', self::isName(...)]),
            TextInput::make('street')
                ->label(__('admin.places.street'))
                ->helperText(__('admin.places.street_hint'))
                ->maxLength(255)
                ->rule(fn (Get $get, ?Place $record): Closure => function (string $attribute, string $value, Closure $fail) use ($get, $record): void {
                    // The imported one may be unknown, and the admin has come only to add a name
                    if ($value === $record?->street) {
                        return;
                    }

                    $city = $record->city ?? City::whereKey($get('city_id'))->first();
                    if ($city !== null && ! app(FindPlaces::class)->find($city, $value, PlaceKind::Street, withHidden: true)->isSure) {
                        $fail(__('admin.places.unknown_street'));
                    }
                })
                ->visible(fn (Get $get, ?Place $record): bool => ($record->kind->value ?? $get('kind')) === PlaceKind::Complex->value),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('names'))
            ->defaultSort('name')
            // "Сорок третя" is one number, not two words
            ->splitSearchTerms(false)
            ->searchPlaceholder(__('admin.places.search'))
            ->emptyStateHeading(__('admin.places.none'))
            ->emptyStateDescription(__('admin.places.none_hint'))
            ->columns([
                TextColumn::make('name')
                    ->label(__('admin.places.name'))
                    ->description(fn (Place $record): string => Str::limit($record->otherNames()->implode(', '), 120))
                    ->wrap()
                    ->searchable(query: self::search(...))
                    ->sortable(),
                TextColumn::make('kind')
                    ->label(__('admin.places.kind'))
                    ->formatStateUsing(fn (PlaceKind $state): string => self::kinds()[$state->value] ?? $state->value)
                    ->badge()
                    ->color('gray')
                    // Only a complex has it, a column of its own would be almost empty
                    ->description(fn (Place $record): ?string => $record->street)
                    ->wrap(),
                TextColumn::make('hidden_at')
                    ->label(__('admin.places.hidden_at'))
                    ->dateTime('d.m.Y')
                    ->badge()
                    ->color('danger')
                    ->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('kind')
                    ->label(__('admin.places.kind'))
                    ->options(self::kinds()),
                Filter::make('hidden')
                    ->label(__('admin.places.only_hidden'))
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('hidden_at')),
            ])
            ->recordActions([
                EditAction::make()
                    ->label(__('admin.places.edit'))
                    ->modalHeading(fn (Place $record): string => $record->name)
                    ->modalSubmitActionLabel(__('admin.places.save'))
                    ->modalWidth(Width::Large)
                    // Not the whole record: the lines of a street on the map are not for the browser
                    ->mutateRecordDataUsing(fn (Place $record): array => [
                        'names' => $record->otherNames()->all(),
                        'street' => $record->street,
                    ])
                    ->using(fn (Place $record, array $data) => DB::transaction(function () use ($record, $data): void {
                        $record->setOtherNames($data['names']);
                        if (array_key_exists('street', $data)) {
                            $record->update(['street' => $data['street']]);
                        }
                    })),
                Action::make('hide')
                    ->label(__('admin.places.hide'))
                    ->icon(Heroicon::EyeSlash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (Place $record): string => __('admin.places.hide').": {$record->name}")
                    ->modalDescription(__('admin.places.hide_hint'))
                    ->hidden(fn (Place $record): bool => $record->hidden_at !== null)
                    ->action(fn (Place $record) => $record->hide()),
                Action::make('unhide')
                    ->label(__('admin.places.unhide'))
                    ->icon(Heroicon::Eye)
                    ->visible(fn (Place $record): bool => $record->hidden_at !== null)
                    ->action(fn (Place $record) => $record->unhide()),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListPlaces::route('/')];
    }

    public static function getModelLabel(): string
    {
        return __('admin.places.one');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.places.many');
    }

    /**
     * By any name of the place in any of the languages, also by a part of a word.
     *
     * @param  Builder<Place>  $query
     */
    private static function search(Builder $query, string $search): void
    {
        $words = PlaceName::of($search)->words;

        $words === []
            ? $query->whereLike('name', "%{$search}%")
            : $query->whereHas('names', function (Builder $names) use ($words): void {
                foreach ($words as $word) {
                    $names->whereLike('normalized', "%{$word}%");
                }
            });
    }

    /**
     * "ЖК" or "вул." alone is not a name: nothing would be found by it.
     */
    private static function isName(): Closure
    {
        return function (string $attribute, string $value, Closure $fail): void {
            if (PlaceName::of($value)->words === []) {
                $fail(__('admin.places.not_name'));
            }
        };
    }

    /**
     * @return array<string, string>
     */
    private static function kinds(): array
    {
        return [
            PlaceKind::Street->value => __('admin.places.kinds.street'),
            PlaceKind::District->value => __('admin.places.kinds.district'),
            PlaceKind::Complex->value => __('admin.places.kinds.complex'),
        ];
    }
}
