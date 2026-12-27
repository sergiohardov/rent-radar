<?php

namespace App\Filament\Resources\Invites\Pages;

use App\Filament\Resources\Invites\InviteResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;

class ListInvites extends ListRecords
{
    protected static string $resource = InviteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('admin.invites.add'))
                ->modalHeading(__('admin.invites.add'))
                ->modalSubmitActionLabel(__('admin.invites.save'))
                ->modalWidth(Width::Large)
                ->createAnother(false),
        ];
    }
}
