<?php

namespace Database\Seeders;

use App\Models\City;
use App\Sources\SourceName;
use Illuminate\Database\Seeder;

/**
 * Cities and the sites read in each. Safe to run again: it updates, not duplicates.
 */
class CitySeeder extends Seeder
{
    public function run(): void
    {
        $odesa = City::updateOrCreate(['name' => 'Одеса', 'region' => 'Одеська область']);

        $odesa->feeds()->updateOrCreate(
            ['source' => SourceName::DimRia],
            ['params' => ['state_id' => 12, 'city_id' => 12]],
        );
    }
}
