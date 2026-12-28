<?php

use App\Contracts\CardSender;
use App\Enums\SourceName;
use App\Models\City;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\Search;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeCardSender;

// ЛУН puts some new listings below the mark, so each poll reads one older page besides the newest listings

beforeEach(function () {
    $this->freezeSecond();
    app()->instance(CardSender::class, new FakeCardSender);
    $this->city = City::factory()->create();
    $this->feed = $this->city->feeds()->create(['source' => SourceName::Lun, 'params' => ['geo_id' => 10016589], 'interval_minutes' => 5]);
    Search::factory()->for($this->city)->create(['started_at' => now()]);
    $this->isDown = false;
    // The pages of the site by number: ids and headers. A number in place of them is the code of a refusal
    // The first one is long enough for the poll itself never to ask for the second
    $this->pages = [1 => array_fill_keys(range(1, 45), 'Flat')];
    Http::fake(function (Request $request) {
        $flat = fn (int $id, string $header) => ['id' => $id, 'section_id' => 2, 'price' => 11000, 'currency' => 'UAH', 'header' => $header];
        $card = basename((string) parse_url($request->url(), PHP_URL_PATH));
        if (ctype_digit($card)) {
            return Http::response(['data' => $flat((int) $card, 'Flat')]);
        }
        $page = $this->isDown ? 503 : ($this->pages[$request['page']] ?? []);

        return is_int($page) ? Http::response('', $page) : Http::response(['data' => array_map($flat, array_keys($page), $page)]);
    });
    $this->poll = function (int $times = 1) {
        foreach (range(1, $times) as $time) {
            $this->artisan('feeds:poll');
            $this->travel(5)->minutes();
        }
    };
    $this->sent = fn (): array => Decision::with('listing')->get()->pluck('listing.external_id')->sort()->values()->all();
});

it('goes on after a page it cannot save or read', function (array|int $page, int $saved) {
    $this->pages[2] = $page;
    ($this->poll)();
    $this->pages[1] = [99 => 'New'] + $this->pages[1];

    ($this->poll)();

    expect($this->feed->refresh())->failures->toBe(0)->read_until_ids->toContain('99')
        ->and(($this->sent)())->toBe(['99'])
        ->and(Listing::whereIn('external_id', ['50', '51'])->count())->toBe($saved);
})->with([
    'one header is too long' => [[50 => str_repeat('a', 300), 51 => 'Flat'], 1],
    'the page is refused' => [403, 0],
]);

it('remembers after a long failure that the first pass is over', function () {
    // page 2 has something, page 3 is empty, so the first pass ends there
    $this->pages[2] = [50 => 'Flat'];
    ($this->poll)(3);
    $this->isDown = true;
    ($this->poll)();
    $this->travel(3)->days();
    $this->isDown = false;
    $this->pages[2] = [50 => 'Flat', 51 => 'New'];

    ($this->poll)(2);

    expect(($this->sent)())->toBe(['51']);
});
