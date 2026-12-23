<?php

namespace Database\Seeders;

use App\Models\Criterion;
use Illuminate\Database\Seeder;

/**
 * The questions people ask most. The model picks from them, so "with a cat" is one
 * question for everybody from the first person on, and its answer is paid for once.
 * Safe to run again.
 */
class CriterionSeeder extends Seeder
{
    /** Up to "Чи можна жити в квартирі влітку" they are the ones models:compare measures */
    private const QUESTIONS = [
        'Чи можна жити з котом?',
        'Чи можна жити з великим собакою?',
        'Чи можна жити з маленьким собакою?',
        'Чи можна жити з дітьми?',
        'Чи є в квартирі меблі?',
        'Чи є посудомийна машина?',
        'Чи треба платити комісію?',
        'Чи здає квартиру сам власник?',
        'Чи є в будинку генератор або резервне живлення?',
        'Чи працює ліфт, коли немає світла?',
        'Чи працює опалення, коли немає світла?',
        'Чи є вода, коли немає світла?',
        'Чи є паркінг?',
        'Чи територія закрита або під охороною?',
        'Чи можна жити в квартирі влітку, без виселення?',
        'Чи можна жити з тваринами?',
        'Чи є балкон або лоджія?',
        'Чи є пральна машина?',
        'Чи є кондиціонер?',
    ];

    public function run(): void
    {
        foreach (self::QUESTIONS as $question) {
            Criterion::firstOrCreate(['question' => $question]);
        }
    }
}
