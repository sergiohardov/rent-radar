<?php

use App\Matching\SearchStatus;
use App\Models\Search;
use App\Money\Currency;

it('adds a sample search in Odesa', function () {
    $this->seed();

    $search = Search::sole();

    expect($search->city->name)->toBe('Одеса')
        ->and($search->price_max)->toBe(15000)
        ->and($search->price_currency)->toBe(Currency::Uah)
        ->and([$search->rooms_min, $search->rooms_max])->toBe([2, 2])
        ->and([$search->floor_min, $search->floor_max])->toBe([null, 10])
        ->and($search->not_last_floor)->toBeFalse()
        ->and([$search->area_min, $search->area_max])->toBe([null, null]);
});

it('can run again without a second search and does not resume a paused one', function () {
    $this->seed();
    Search::sole()->update(['status' => SearchStatus::Paused]);
    $this->seed();

    expect(Search::sole()->status)->toBe(SearchStatus::Paused);
});
