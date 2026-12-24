<?php

use App\Matching\SearchStatus;
use App\Models\Search;
use App\Models\User;
use App\Money\Currency;
use App\Questions\Answer;

it('adds a sample search in Odesa for the first person in the bot', function () {
    [$first] = User::factory(2)->create();
    $this->seed();

    $search = Search::sole();

    expect($search->user->is($first))->toBeTrue()
        ->and($search->city->name)->toBe('Одеса')
        ->and($search->price_max)->toBe(15000)
        ->and($search->price_currency)->toBe(Currency::Uah)
        ->and([$search->rooms_min, $search->rooms_max])->toBe([2, 2])
        ->and([$search->floor_min, $search->floor_max])->toBe([null, 10])
        ->and($search->not_last_floor)->toBeFalse()
        ->and([$search->area_min, $search->area_max])->toBe([null, null])
        ->and($search->wishes->pluck('expected', 'wish')->all())->toBe([
            'Можна з котом' => Answer::Yes,
            'Вода без світла' => Answer::Yes,
            'Посудомийна машина' => Answer::Yes,
            'Без комісії' => Answer::No,
        ])
        ->and($search->wishes->where('required', true)->pluck('wish')->all())->toBe(['Можна з котом', 'Вода без світла']);
});

it('can run again without a second search and does not resume a paused one', function () {
    User::factory()->create();
    $this->seed();
    Search::sole()->update(['status' => SearchStatus::Paused, 'text' => 'Трикімнатна']);
    $this->seed();

    expect(Search::sole()->status)->toBe(SearchStatus::Paused)
        // the text of another search must not stay with these conditions
        ->and(Search::sole()->text)->toBeNull()
        ->and(Search::sole()->wishes)->toHaveCount(4);
});

it('adds no search while there is no one in the bot', function () {
    $this->seed();

    expect(Search::count())->toBe(0);
});
