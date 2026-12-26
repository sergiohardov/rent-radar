<?php

namespace Database\Seeders;

use App\Models\City;
use App\Places\PlaceKind;
use Illuminate\Database\Seeder;

/**
 * Districts by hand, not from the map: there they are called "Район IV-1 «Південно-Західний»".
 * Safe to run again: a district keeps its id, new names are added.
 */
class DistrictSeeder extends Seeder
{
    /** The present name => what else people and sites call it. The city is officially divided into these four */
    private const ODESA_BOROUGHS = [
        'Київський' => ['Киевский'],
        'Пересипський' => ['Пересыпский', 'Суворовський', 'Суворовский'],
        'Приморський' => ['Приморский'],
        'Хаджибейський' => ['Хаджибейский', 'Малиновський', 'Малиновский'],
    ];

    private const ODESA = [
        'Аркадія' => ['Аркадия'],
        'Ближні Млини' => ['Ближние Мельницы'],
        'Бугаївка' => ['Бугаевка'],
        'Великий Фонтан' => ['Большой Фонтан'],
        'Вузівський' => ['Вузовский', 'Вузовський'],
        'Дальні Млини' => ['Дальние Мельницы'],
        'Дача Ковалевського' => ['Дача Ковалевского'],
        'Дмитрівка' => ['Дмитриївка', 'Дмитриевка'],
        'Крива Балка' => ['Кривая Балка'],
        'Курсаки' => ['Курсакі'],
        'Ланжерон' => [],
        'Лузанівка' => ['Лузановка'],
        'Малий Фонтан' => ['Малый Фонтан'],
        'Молдаванка' => [],
        'Отрада' => ['Відрада'],
        'Пересип' => ['Пересыпь'],
        'Південний' => ['Южный'],
        'Південно-Західний' => ['Юго-Западный'],
        'Селище Котовського' => ['Поселок Котовского', 'Містечко Котовського', 'Поскот'],
        'Середній Фонтан' => ['Средний Фонтан'],
        'Слобідка' => ['Слободка', 'Романівка', 'Романовка'],
        'Суднобудівний' => ['Суднобудівний сел.', 'Судостроительный'],
        'Таїрова' => ['Таирова', 'Таїровський', 'Таировский', 'Таирово'],
        'Центр' => [],
        'Черемушки' => ['Черёмушки', 'Черьомушки'],
        'Чорноморка' => ['Черноморка', 'Люстдорф'],
        'Чубаївка' => ['Чубаевка'],
        'Шкільний' => ['Школьный'],
    ];

    public function run(): void
    {
        $odesa = City::where('name', 'Одеса')->sole();

        foreach ([[self::ODESA_BOROUGHS, true], [self::ODESA, false]] as [$districts, $isBorough]) {
            foreach ($districts as $name => $others) {
                $place = $odesa->places()->updateOrCreate(
                    ['kind' => PlaceKind::District, 'name' => $name],
                    ['is_borough' => $isBorough],
                );

                foreach ([$name, ...$others] as $one) {
                    $place->addName($one);
                }
            }
        }
    }
}
