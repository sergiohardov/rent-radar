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

    private const KYIV = [
        'Київ-Пасажирський' => ['Вокзал', 'Залізничний вокзал', 'Железнодорожный вокзал', 'ЖД вокзал'],
        'ВДНГ' => ['ВДНХ', 'Виставка досягнень'],
    ];

    public function run(): void
    {
        foreach (['Одеса' => self::ODESA, 'Київ' => self::KYIV] as $cityName => $landmarks) {
            $city = City::firstWhere('name', $cityName);
            if ($city === null) {
                continue;
            }

            foreach ($landmarks as $name => $others) {
                $place = $city->places()->firstOrCreate(['kind' => PlaceKind::Landmark, 'name' => $name]);

                foreach ([$name, ...$others] as $one) {
                    $place->addName($one);
                }
            }
        }
    }
}
