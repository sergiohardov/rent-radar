<?php

namespace Database\Seeders;

use App\Models\City;
use App\Places\PlaceKind;
use Illuminate\Database\Seeder;

/**
 * What people call the landmarks the map names officially: nobody says "Одеса-Головна". Where they
 * are, places:import finds out, before or after this. Safe to run again.
 */
class LandmarkSeeder extends Seeder
{
    /** The name on the map => what people say */
    private const ODESA = [
        'Одеса-Головна' => ['Вокзал', 'Залізничний вокзал', 'Железнодорожный вокзал', 'ЖД вокзал'],
        'Центральний автовокзал "Одеса" (АС-1)' => ['Автовокзал', 'Центральный автовокзал'],
        'Дендропарк Перемоги' => ['Парк Перемоги', 'Парк Победы'],
        'Ринок "Привоз"' => ['Привоз', 'Рынок Привоз'],
        'Національний університет «Одеська політехніка»' => ['Політех', 'Политех'],
    ];

    public function run(): void
    {
        $odesa = City::where('name', 'Одеса')->sole();

        foreach (self::ODESA as $name => $others) {
            $place = $odesa->places()->firstOrCreate(['kind' => PlaceKind::Landmark, 'name' => $name]);

            foreach ([$name, ...$others] as $one) {
                $place->addName($one);
            }
        }
    }
}
