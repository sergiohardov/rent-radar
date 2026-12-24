<?php

namespace App\Filament\Resources\Users;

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
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->withCount(['modelCalls as readings' => self::lastMonth(...)])
                ->withSum(['modelCalls as readings_cost' => self::lastMonth(...)], 'cost'))
            ->columns([
                TextColumn::make('name')
                    ->label(__('admin.users.name'))
                    ->searchable(),
                TextColumn::make('username')
                    ->label(__('admin.users.username'))
                    ->prefix('@')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('created_at')
                    ->label(__('admin.users.created_at'))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                TextColumn::make('readings')
                    ->label(__('admin.users.readings'))
                    ->description(fn (User $record): ?string => $record->getAttribute('readings') > 0
                        ? '$'.number_format($record->getAttribute('readings_cost') / 1_000_000, 4)
                        : null)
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
        $calls->where('created_at', '>=', now()->subDays(30));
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
