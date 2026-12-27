<?php

namespace App\Filament\Resources\Criteria;

use App\Enums\Answer;
use App\Filament\Resources\Criteria\Pages\ListCriteria;
use App\Models\Criterion;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Resource;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The questions the model answers about listings. New ones come from the wishes of people, and two
 * may ask one thing: then every listing is paid for twice, and an admin joins them.
 */
class CriterionResource extends Resource
{
    protected static ?string $model = Criterion::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQuestionMarkCircle;

    protected static ?int $navigationSort = 65;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount([
                'wishes', 'answers', 'answers as yes' => fn (Builder $answers) => $answers->where('answer', Answer::Yes),
            ]))
            ->defaultSort('wishes_count', 'desc')
            ->columns([
                TextColumn::make('question')
                    ->label(__('admin.criteria.question'))
                    ->searchable()
                    ->wrap(),
                TextColumn::make('wishes_count')
                    ->label(__('admin.criteria.searches'))
                    ->sortable(),
                TextColumn::make('answers_count')
                    ->label(__('admin.criteria.answers'))
                    ->sortable(),
                TextColumn::make('yes_share')
                    ->label(__('admin.criteria.yes_share'))
                    ->state(fn (Criterion $record): ?string => $record->getAttribute('answers_count') > 0
                        ? round($record->getAttribute('yes') / $record->getAttribute('answers_count') * 100).'%'
                        : null)
                    ->placeholder('-'),
            ])
            ->recordActions([
                Action::make('merge')
                    ->label(__('admin.criteria.merge'))
                    ->icon(Heroicon::ArrowsPointingIn)
                    ->modalHeading(fn (Criterion $record): string => $record->question)
                    ->modalDescription(__('admin.criteria.merge_hint'))
                    ->modalSubmitActionLabel(__('admin.criteria.merge'))
                    ->modalWidth(Width::Large)
                    ->schema([
                        Select::make('into')
                            ->label(__('admin.criteria.into'))
                            ->options(fn (Criterion $record): array => Criterion::whereKeyNot($record->id)->orderBy('question')->pluck('question', 'id')->all())
                            ->searchable()
                            ->required(),
                    ])
                    ->action(fn (Criterion $record, array $data) => $record->mergeInto(Criterion::whereKey($data['into'])->firstOrFail())),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListCriteria::route('/')];
    }

    public static function getModelLabel(): string
    {
        return __('admin.criteria.one');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.criteria.many');
    }
}
