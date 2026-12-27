<?php

namespace App\Filament\Resources\Feedback;

use App\Enums\Answer;
use App\Enums\FeedbackStatus;
use App\Filament\Resources\Feedback\Pages\ListFeedback;
use App\Models\Feedback;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * What people have said about wrong cards. An admin sees all the bot decided by and says
 * whether it was wrong. The mistakes are then used to check the model, see models:compare.
 */
class FeedbackResource extends Resource
{
    protected static ?string $model = Feedback::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFlag;

    protected static ?int $navigationSort = 60;

    private const COLORS = ['new' => 'warning', 'confirmed' => 'danger', 'rejected' => 'gray'];

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user', 'criterion'))
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading(__('admin.feedback.none'))
            ->emptyStateDescription(__('admin.feedback.none_hint'))
            ->columns([
                TextColumn::make('reason')
                    ->label(__('admin.feedback.reason'))
                    ->formatStateUsing(fn (Feedback $record): string => __("feedback.reasons.{$record->reason->value}"))
                    ->description(fn (Feedback $record): ?string => $record->criterion?->question)
                    ->wrap(),
                TextColumn::make('user.name')
                    ->label(__('admin.feedback.user'))
                    ->description(fn (Feedback $record): ?string => $record->created_at?->timezone(FilamentTimezone::get())->format('d.m.Y H:i')),
                TextColumn::make('comment')
                    ->label(__('admin.feedback.comment'))
                    ->limit(120)
                    ->placeholder('-')
                    ->wrap(),
                TextColumn::make('status')
                    ->label(__('admin.feedback.status'))
                    ->badge()
                    ->formatStateUsing(fn (FeedbackStatus $state): string => __("admin.feedback.statuses.{$state->value}"))
                    ->color(fn (FeedbackStatus $state): string => self::COLORS[$state->value]),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.feedback.status'))
                    ->options(array_map(fn (FeedbackStatus $status): string => __("admin.feedback.statuses.{$status->value}"), array_column(FeedbackStatus::cases(), null, 'value')))
                    ->default(FeedbackStatus::New->value),
            ])
            ->recordActions([
                Action::make('look')
                    ->label(__('admin.feedback.look'))
                    ->icon(Heroicon::MagnifyingGlass)
                    ->modalHeading(fn (Feedback $record): string => __("feedback.reasons.{$record->reason->value}"))
                    ->modalDescription(fn (Feedback $record): ?string => $record->comment)
                    ->modalWidth(Width::FourExtraLarge)
                    ->schema([
                        ...self::details(),
                        // Only a mistake of the model can be checked again later
                        Select::make('right_answer')
                            ->label(fn (Feedback $record): string => __('admin.feedback.right_answer', ['question' => $record->criterion?->question]))
                            ->helperText(__('admin.feedback.right_answer_hint'))
                            ->options(array_map(fn (Answer $answer): string => __("admin.feedback.is.{$answer->value}"), array_column(Answer::cases(), null, 'value')))
                            ->visible(fn (Feedback $record): bool => $record->criterion !== null),
                    ])
                    ->modalSubmitActionLabel(__('admin.feedback.confirm'))
                    ->color('primary')
                    ->extraModalFooterActions(fn (Action $action): array => [
                        $action->makeModalSubmitAction('reject', arguments: ['reject' => true])->label(__('admin.feedback.reject'))->color('gray'),
                    ])
                    ->action(fn (Feedback $record, array $arguments, array $data) => $record->update([
                        'status' => ($arguments['reject'] ?? false) ? FeedbackStatus::Rejected : FeedbackStatus::Confirmed,
                        'right_answer' => $data['right_answer'] ?? null,
                    ]))
                    ->modalCancelActionLabel(__('admin.feedback.close')),
            ]);
    }

    /**
     * From the snapshot, not from the listing: it may have changed since then.
     *
     * @return array<Section>
     */
    private static function details(): array
    {
        return [
            Section::make(__('admin.feedback.card'))->compact()->schema([self::text('card', fn (Feedback $record): string => $record->snapshot['card'])]),
            Section::make(__('admin.feedback.search'))->compact()->schema([self::text('search', fn (Feedback $record): string => $record->snapshot['search'])]),
            Section::make(__('admin.feedback.answers'))->compact()
                ->visible(fn (Feedback $record): bool => $record->snapshot['answers'] !== [])
                ->schema([self::text('answers', fn (Feedback $record): string => implode("\n", array_map(
                    fn (array $answer): string => "{$answer['question']} ".__("admin.feedback.is.{$answer['answer']}").($answer['quote'] !== null ? " «{$answer['quote']}»" : ''),
                    $record->snapshot['answers'],
                )))]),
            Section::make(__('admin.feedback.listing'))->compact()->collapsed()->schema([
                TextEntry::make('url')
                    ->hiddenLabel()
                    ->state(__('admin.feedback.open_listing'))
                    ->url(fn (Feedback $record): ?string => $record->snapshot['listing']['url'] ?? null, shouldOpenInNewTab: true)
                    ->color('primary'),
                self::text('listing', fn (Feedback $record): string => collect($record->snapshot['listing'])
                    ->except('url')
                    ->filter(fn (mixed $value): bool => $value !== null && $value !== [])
                    ->map(fn (mixed $value, string $field): string => "{$field}: ".(is_scalar($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE)))
                    ->implode("\n")),
            ]),
        ];
    }

    /**
     * @param  Closure(Feedback): string  $text
     */
    private static function text(string $name, Closure $text): TextEntry
    {
        return TextEntry::make($name)
            ->hiddenLabel()
            ->state(fn (Feedback $record): HtmlString => new HtmlString(nl2br(e(trim($text($record))))))
            ->html()
            ->extraAttributes(['style' => 'overflow-wrap: anywhere']);
    }

    /**
     * How many wait for an admin.
     */
    public static function getNavigationBadge(): ?string
    {
        return (string) Feedback::where('status', FeedbackStatus::New)->count() ?: null;
    }

    public static function getPages(): array
    {
        return ['index' => ListFeedback::route('/')];
    }

    public static function getModelLabel(): string
    {
        return __('admin.feedback.one');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.feedback.many');
    }
}
