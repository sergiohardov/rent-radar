<?php

namespace App\Filament\Resources\Invites;

use App\Filament\Resources\Invites\Pages\ListInvites;
use App\Models\Invite;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Links that let new people into the bot. An invite is never edited: revoke it and create another.
 */
class InviteResource extends Resource
{
    protected static ?string $model = Invite::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static ?int $navigationSort = 50;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('note')
                ->label(__('admin.invites.note'))
                ->helperText(__('admin.invites.note_hint'))
                ->required()
                ->maxLength(255),
            TextInput::make('max_uses')
                ->label(__('admin.invites.max_uses'))
                ->integer()
                ->required()
                ->minValue(1)
                ->maxValue(1000)
                ->default(1),
            DatePicker::make('expires_at')
                ->label(__('admin.invites.expires_at'))
                ->helperText(__('admin.invites.expires_at_hint'))
                ->minDate(fn (): string => self::today()->toDateString())
                ->default(fn (): string => self::today()->addDays(30)->toDateString())
                // The chosen day counts in full, by Kyiv time. The database keeps UTC
                ->dehydrateStateUsing(fn (?string $state): ?Carbon => $state === null
                    ? null
                    : Carbon::parse($state, FilamentTimezone::get())->endOfDay()->utc()),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // One query counts people for all rows at once
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount('users'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('note')
                    ->label(__('admin.invites.note')),
                // The whole link is too long for the table: it shows the code and copies the link
                TextColumn::make('code')
                    ->label(__('admin.invites.link'))
                    ->icon(Heroicon::OutlinedClipboard)
                    ->tooltip(fn (Invite $record): string => __($record->link() !== null ? 'admin.invites.copy' : 'admin.invites.no_bot'))
                    ->copyable(fn (Invite $record): bool => $record->link() !== null)
                    ->copyableState(fn (Invite $record): ?string => $record->link())
                    ->copyMessage(__('admin.invites.copied')),
                TextColumn::make('used')
                    ->label(__('admin.invites.used'))
                    ->state(fn (Invite $record): string => "{$record->users_count} / {$record->max_uses}"),
                TextColumn::make('expires_at')
                    ->label(__('admin.invites.expires_at'))
                    ->dateTime('d.m.Y')
                    ->placeholder(__('admin.invites.no_end_date')),
                TextColumn::make('revoked_at')
                    ->label(__('admin.invites.revoked_at'))
                    ->dateTime('d.m.Y H:i')
                    ->badge()
                    ->color('danger')
                    ->placeholder('-'),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->label(__('admin.invites.revoke'))
                    ->icon(Heroicon::NoSymbol)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (Invite $record): string => __('admin.invites.revoke').": {$record->note}")
                    ->modalDescription(__('admin.invites.revoke_hint'))
                    ->hidden(fn (Invite $record): bool => $record->revoked_at !== null)
                    ->action(fn (Invite $record) => $record->revoke()),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListInvites::route('/')];
    }

    public static function getModelLabel(): string
    {
        return __('admin.invites.one');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.invites.many');
    }

    private static function today(): Carbon
    {
        return Carbon::now(FilamentTimezone::get());
    }
}
