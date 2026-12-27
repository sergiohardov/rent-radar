<?php

namespace App\Filament\Resources\Places\Pages;

use App\Filament\Resources\Places\PlaceResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;

class ListPlaces extends ListRecords
{
    protected static string $resource = PlaceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('admin.places.add'))
                ->modalHeading(__('admin.places.add'))
                ->modalSubmitActionLabel(__('admin.places.save_new'))
                ->modalWidth(Width::Large)
                ->createAnother(false)
                ->schema(PlaceResource::newPlaceFields())
                ->using(PlaceResource::add(...)),
        ];
    }
}
