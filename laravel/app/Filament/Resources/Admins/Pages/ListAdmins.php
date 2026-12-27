<?php

namespace App\Filament\Resources\Admins\Pages;

use App\Filament\Resources\Admins\AdminResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;

class ListAdmins extends ListRecords
{
    protected static string $resource = AdminResource::class;

    protected function getHeaderActions(): array
    {
        // Opens a dialog, because the resource has no separate create page
        return [
            CreateAction::make()
                ->label(__('admin.admins.add'))
                ->modalHeading(__('admin.admins.add'))
                ->modalSubmitActionLabel(__('admin.admins.save'))
                ->modalWidth(Width::Large)
                ->createAnother(false),
        ];
    }
}
