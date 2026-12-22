<?php

namespace Database\Seeders;

use App\Models\City;
use App\Models\Search;
use App\Money\Currency;
use Illuminate\Database\Seeder;

/**
 * A sample search, until people create theirs in the bot: "a two-room flat in
 * Odesa, up to the 10th floor, up to 15 thousand hryvnias". Safe to run again.
 */
class SearchSeeder extends Seeder
{
    public function run(): void
    {
        $odesa = City::where('name', 'Одеса')->where('region', 'Одеська область')->firstOrFail();

        Search::updateOrCreate(['city_id' => $odesa->id], [
            'price_max' => 15000,
            'price_currency' => Currency::Uah,
            'rooms_min' => 2,
            'rooms_max' => 2,
            'floor_max' => 10,
        ]);
    }
}
