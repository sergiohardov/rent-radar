<?php

namespace Database\Seeders;

use App\Enums\Answer;
use App\Enums\Condition;
use App\Enums\Currency;
use App\Enums\DecisionStatus;
use App\Enums\FeedbackReason;
use App\Enums\SourceName;
use App\Models\City;
use App\Models\Criterion;
use App\Models\Decision;
use App\Models\Feedback;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Models\Search;
use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Invented flats with ready decisions, to look at the panel without a bot and a key of a model:
 * two people, what came to each of them and why the rest did not. Safe to run again.
 */
class DemoSeeder extends Seeder
{
    private const QUESTIONS = ['cat' => 'Чи можна жити з котом?', 'dishwasher' => 'Чи є посудомийна машина?', 'water' => 'Чи є вода, коли немає світла?'];

    /** Site, street, district, price, currency, rooms, floor, of floors, area, text, minutes ago, answers, marks of the site */
    private const LISTINGS = [
        [SourceName::DimRia, 'вул. Генуезька', 'Аркадія', 14500, Currency::Uah, 2, 7, 16, 54, 'Світла двокімнатна біля моря. З котиком можна, на кухні посудомийка. Вода є й без світла: у будинку генератор.', 20,
            ['cat' => [Answer::Yes, 'З котиком можна'], 'dishwasher' => [Answer::Yes, 'на кухні посудомийка'], 'water' => [Answer::Yes, 'Вода є й без світла']], []],
        [SourceName::Olx, null, 'Приморський', 13000, Currency::Uah, 2, 4, 9, 48, 'Здам квартиру на Канатній. Тварини за домовленістю.', 55,
            ['cat' => [Answer::Conditional, 'Тварини за домовленістю'], 'dishwasher' => [Answer::Unknown, null], 'water' => [Answer::Unknown, null]], []],
        [SourceName::Lun, 'вулиця Академіка Сахарова', 'Селище Котовського', 11000, Currency::Uah, 2, 3, 10, 60, 'Двокімнатна після ремонту, поруч школа і парк.', 130,
            ['cat' => [Answer::No, 'Без тварин'], 'dishwasher' => [Answer::Unknown, null], 'water' => [Answer::Unknown, null]], ['Без тварин', 'Працює без світла: опалення, інтернет']],
        [SourceName::DimRia, 'вул. Канатна', 'Центр', 700, Currency::Usd, 2, 5, 5, 70, 'Простора квартира в центрі, висока стеля.', 180, [], []],
        [SourceName::Olx, null, 'Київський', 9000, Currency::Uah, 1, 2, 9, 34, 'Однокімнатна на Таїрова, поруч ринок.', 240, [], []],
        [SourceName::Lun, 'Люстдорфська дорога', 'Таїрова', 12000, Currency::Uah, 2, 14, 24, 58, 'Квартира в новобудові, закрита територія.', 300, [], []],
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('These flats are invented, real people would get them.');
        }

        $this->call([CitySeeder::class, CriterionSeeder::class]);
        $odesa = City::where('name', 'Одеса')->sole();
        $criteria = array_map(fn (string $question) => Criterion::firstOrCreate(['question' => $question]), self::QUESTIONS);

        // Not reachable: the bot must not write to people who do not exist
        $olena = $this->person(1, 'Олена (демо)');
        $ihor = $this->person(2, 'Ігор (демо)');
        $family = $this->search($olena, $odesa, ['price_max' => 15000, 'rooms_min' => 2, 'rooms_max' => 2, 'floor_max' => 10]);
        $this->search($ihor, $odesa, ['price_max' => 10000, 'rooms_min' => 1, 'rooms_max' => 1]);
        foreach (['cat' => ['Можна з котом', true], 'dishwasher' => ['Посудомийна машина', false], 'water' => ['Вода без світла', false]] as $name => [$wish, $required]) {
            $family->wishes()->updateOrCreate(['criterion_id' => $criteria[$name]->id], ['wish' => $wish, 'expected' => Answer::Yes, 'required' => $required]);
        }

        // The newest has the largest id, as in life
        foreach (array_reverse(self::LISTINGS) as $number => [$source, $street, $district, $price, $currency, $rooms, $floor, $floors, $area, $text, $minutes, $answers, $details]) {
            $time = now()->subMinutes($minutes);
            $listing = Listing::updateOrCreate(['source' => $source, 'external_id' => "demo-{$number}"], [
                'city_id' => $odesa->id, 'original_key' => "demo:{$number}", 'url' => $source === SourceName::Lun ? 'https://rieltor.ua/' : 'https://example.com/',
                'description' => $text, 'details' => $details, 'street' => $street, 'district' => $district, 'address' => implode(' · ', array_filter([$street, $district])),
                'price' => $price, 'currency' => $currency, 'rooms' => $rooms, 'floor' => $floor, 'floors_total' => $floors, 'area' => $area,
                'photo_urls' => [], 'raw' => [], 'published_at' => $time, 'last_checked_at' => $time,
            ]);
            $listing->forceFill(['created_at' => $time])->save();

            foreach ($answers as $name => [$answer, $quote]) {
                ListingAnswer::updateOrCreate(['listing_id' => $listing->id, 'criterion_id' => $criteria[$name]->id], ['answer' => $answer, 'quote' => $quote]);
            }

            if ($answers !== []) {
                $isRejected = $answers['cat'][0] === Answer::No;
                Decision::updateOrCreate(['search_id' => $family->id, 'listing_id' => $listing->id], [
                    'status' => $isRejected ? DecisionStatus::Rejected : DecisionStatus::Approved,
                    'reason' => $isRejected ? "Можна з котом: «{$answers['cat'][1]}»" : null,
                    'unknown' => $street === null ? [Condition::Place] : [],
                    'euro_two_room' => false,
                    'sent_at' => $isRejected ? null : $time->copy()->addMinute(),
                ]);
            }
        }

        $wrong = $family->decisions()->whereNotNull('sent_at')->latest('id')->firstOrFail();
        Feedback::give($wrong, FeedbackReason::Place)->update(['comment' => 'Це не Аркадія, а сусідній район']);
    }

    private function person(int $number, string $name): User
    {
        $user = User::updateOrCreate(['telegram_id' => $number], ['name' => $name]);
        $user->markBotBlocked();

        return $user;
    }

    /**
     * @param  array<string, int>  $conditions
     */
    private function search(User $user, City $city, array $conditions): Search
    {
        return Search::updateOrCreate(['user_id' => $user->id], ['city_id' => $city->id, ...$conditions]);
    }
}
