<?php

namespace App\Filament\Resources\Users;

use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\ModelCall;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * People who use the bot. They appear when they write to it, so there is
 * nothing to create or edit here: an admin only closes and opens access.
 */
class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->description(__('admin.users.month'))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->withCount(['modelCalls as readings' => self::lastMonth(...)])
                ->withSum(['sharedCalls as spent' => self::lastMonth(...)], 'model_call_shares.cost')
                ->withCount(['decisions as cards' => fn (Builder $decisions) => $decisions->where('sent_at', '>=', now()->subDays(30))]))
            ->columns([
                TextColumn::make('name')
                    ->label(__('admin.users.name'))
                    // Its own column would push the buttons out of the table
                    ->description(fn (User $record): ?string => $record->username !== null ? "@{$record->username}" : null)
                    ->searchable(['name', 'username']),
                TextColumn::make('created_at')
                    ->label(__('admin.users.created_at'))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                TextColumn::make('readings')
                    ->label(__('admin.users.readings'))
                    ->sortable(),
                TextColumn::make('cards')
                    ->label(__('admin.users.cards'))
                    ->sortable(),
                TextColumn::make('spent')
                    ->label(__('admin.users.spent'))
                    ->formatStateUsing(fn (int|string $state): string => '$'.number_format((int) $state / 1_000_000, 4))
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('blocked_at')
                    ->label(__('admin.users.blocked_at'))
                    ->dateTime('d.m.Y H:i')
                    ->badge()
                    ->color('danger')
                    ->placeholder('-'),
            ])
            ->filters([
                Filter::make('blocked')
                    ->label(__('admin.users.only_blocked'))
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('blocked_at')),
            ])
            ->recordActions([
                Action::make('block')
                    ->label(__('admin.users.block'))
                    ->icon(Heroicon::LockClosed)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record): string => __('admin.users.block').": {$record->name}")
                    ->modalDescription(__('admin.users.block_hint'))
                    ->hidden(fn (User $record): bool => $record->isBlocked())
                    ->action(fn (User $record) => $record->block()),
                Action::make('unblock')
                    ->label(__('admin.users.unblock'))
                    ->icon(Heroicon::LockOpen)
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record): string => __('admin.users.unblock').": {$record->name}")
                    ->visible(fn (User $record): bool => $record->isBlocked())
                    ->action(fn (User $record) => $record->unblock()),
            ]);
    }

    /**
     * @param  Builder<ModelCall>  $calls
     */
    private static function lastMonth(Builder $calls): void
    {
        $calls->where('model_calls.created_at', '>=', now()->subDays(30));
    }

    public static function getPages(): array
    {
        return ['index' => ListUsers::route('/')];
    }

    public static function getModelLabel(): string
    {
        return __('admin.users.one');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.users.many');
    }
}
