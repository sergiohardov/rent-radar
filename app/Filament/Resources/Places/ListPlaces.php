<?php

namespace App\Filament\Resources\Places;

use App\Models\Place;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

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
                ->using(fn (array $data): Place => DB::transaction(function () use ($data): Place {
                    $place = Place::create(Arr::except($data, 'names'));
                    $place->setOtherNames($data['names']);

                    return $place;
                })),
        ];
    }
}
