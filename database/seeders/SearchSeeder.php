<?php

namespace Database\Seeders;

use App\Models\City;
use App\Models\Criterion;
use App\Models\Search;
use App\Models\User;
use App\Money\Currency;
use App\Questions\Answer;
use Illuminate\Database\Seeder;

/**
 * A sample search, until people create theirs in the bot: "a two-room flat in
 * Odesa, up to the 10th floor, up to 15 thousand hryvnias, cats allowed and water
 * during outages, better with a dishwasher and no commission". It goes to the first
 * person who has entered the bot. Safe to run again.
 */
class SearchSeeder extends Seeder
{
    /** The wish, the question, the wanted answer, is it required */
    private const WISHES = [
        ['Можна з котом', 'Чи можна жити з котом?', Answer::Yes, true],
        ['Вода без світла', 'Чи є вода, коли немає світла?', Answer::Yes, true],
        ['Посудомийна машина', 'Чи є посудомийна машина?', Answer::Yes, false],
        // The question is about the commission, the wish is to do without it
        ['Без комісії', 'Чи треба платити комісію?', Answer::No, false],
    ];

    public function run(): void
    {
        $user = User::oldest('id')->first();
        if ($user === null) {
            $this->command?->warn('No one has entered the bot yet, so there is no one to search for.');

            return;
        }

        $odesa = City::where('name', 'Одеса')->where('region', 'Одеська область')->firstOrFail();

        $search = Search::updateOrCreate(['user_id' => $user->id, 'city_id' => $odesa->id], [
            'price_max' => 15000,
            'price_currency' => Currency::Uah,
            'rooms_min' => 2,
            'rooms_max' => 2,
            'floor_max' => 10,
            // It would tell about other conditions, and the model reads it at every correction
            'text' => null,
        ]);

        foreach (self::WISHES as [$wish, $question, $expected, $required]) {
            $search->wishes()->updateOrCreate(
                ['criterion_id' => Criterion::firstOrCreate(['question' => $question])->id],
                ['wish' => $wish, 'expected' => $expected, 'required' => $required],
            );
        }
    }
}
