<?php

namespace App\Filament\Resources\Admins;

use App\Filament\Resources\Admins\Pages\ListAdmins;
use App\Models\Admin;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * People who sign in to this panel. All admins are equal: any of them can add or delete another.
 */
class AdminResource extends Resource
{
    protected static ?string $model = Admin::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    // Below the other sections
    protected static ?int $navigationSort = 100;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')
                ->label(__('admin.admins.name'))
                ->required()
                ->maxLength(255),
            TextInput::make('email')
                ->label(__('admin.admins.email'))
                ->helperText(__('admin.admins.email_hint'))
                ->email()
                ->required()
                ->unique()
                ->maxLength(255),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->label(__('admin.admins.name')),
                TextColumn::make('email')
                    ->label(__('admin.admins.email')),
                TextColumn::make('created_at')
                    ->label(__('admin.admins.created_at'))
                    ->dateTime('d.m.Y H:i'),
            ])
            ->recordActions([
                DeleteAction::make()
                    ->modalHeading(fn (Admin $record): string => __('admin.admins.delete').": {$record->name}")
                    ->modalDescription(__('admin.admins.delete_hint'))
                    // Nobody can delete themselves, so at least one admin always stays
                    ->hidden(fn (Admin $record): bool => $record->is(auth()->user())),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListAdmins::route('/')];
    }

    public static function getModelLabel(): string
    {
        return __('admin.admins.one');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.admins.many');
    }
}
