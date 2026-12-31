<?php

use App\Contracts\CardSender;
use App\Enums\DecisionStatus;
use App\Enums\NeighbourTrust;
use App\Enums\PlaceKind;
use App\Enums\SearchStatus;
use App\Enums\SourceName;
use App\Exceptions\TelegramDown;
use App\Jobs\SendCard;
use App\Jobs\ShowResults;
use App\Jobs\TellResults;
use App\Models\City;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\Place;
use App\Models\Search;
use App\Models\User;
use App\Services\Matching\FieldFilter;
use App\Services\Places\PlaceName;
use App\Services\Places\Shape;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Tests\Fakes\FakeCardSender;

// A search looks through the listings of the city by five, and then says how many are left

const COLLECTING = 'Зараз збираю оголошення в цьому місті, це може тривати кілька годин. Що підходить, надсилатиму одразу.';
const CHECKING = 'Перевіряю, що є зараз. Відповім за кілька хвилин.';
const NOTHING = 'Нових варіантів за цими умовами зараз немає. Щойно з’являться, надішлю їх сюди.';

beforeEach(function () {
    $this->freezeSecond();
    app()->instance(CardSender::class, $this->sender = new FakeCardSender);
    $this->city = City::factory()->create();
    $this->site = function (SourceName $source = SourceName::DimRia, bool $isRead = true) {
        $feed = $this->city->feeds()->create(['source' => $source, 'params' => []]);
        $feed->forceFill(['baseline_at' => $isRead ? now()->subDay() : null])->save();
    };
    $this->search = Search::factory()->for($this->city)->for(User::factory()->state(['telegram_id' => 1]))
        ->create(['started_at' => now(), 'remaining' => ShowResults::PAGE]);
    $this->flats = fn (int $count, array $columns = []) => Listing::factory($count)->for($this->city)
        ->create(['status' => 'active', 'last_checked_at' => now(), ...$columns]);
    // The messages of the bot after a page
    $this->show = function (): array {
        $bot = telegramAnswers();
        ShowResults::dispatch($this->search->id);

        return array_map(fn (array $call) => json_decode((string) $call['request']->getBody(), true)['text'], $bot->getRequestHistory());
    };
});

it('says how many are left and offers them', function () {
    ($this->site)();
    ($this->flats)(7);

    expect(($this->show)())->toBe(['Надіслав 5, лишилося 2.'])
        ->and($this->sender->sent)->toHaveCount(5)
        ->and($this->search->refresh()->remaining)->toBe(0);
});

describe('when the site does not tell the place of every flat', function () {
    beforeEach(function () {
        ($this->site)();
        $district = Place::factory()->for($this->city)->create(['kind' => PlaceKind::District, 'name' => 'Аркадія']);
        $district->names()->create(['name' => 'Аркадія', 'normalized' => PlaceName::of('Аркадія')->normalized()]);
        $this->search->places()->create(['place_id' => $district->id, 'kind' => PlaceKind::District, 'mention' => 'Аркадія', 'wanted' => true]);
        // The flats without a district are newer
        $this->exact = ($this->flats)(3, ['district' => 'Аркадія', 'published_at' => now()->subDay()])->modelKeys();
        $this->unsure = ($this->flats)(4, ['district' => null, 'published_at' => now()])->modelKeys();
        $this->chosen = fn (): array => $this->search->decisions()->orderBy('id')->pluck('listing_id')->all();
    });

    it('sends the flats that are surely there first', function () {
        ($this->show)();

        // The newer of the two goes first within each group
        expect(($this->chosen)())->toBe([...array_reverse($this->exact), ...array_slice(array_reverse($this->unsure), 0, 2)]);
    });

    it('sends those where the owner or a house around names the place before the rest', function () {
        // The oldest of all. Another one only mentions the place
        $nearby = ($this->flats)(1, ['district' => null, 'nearby_districts' => ['districts' => [['Аркадія']], 'boroughs' => []], 'published_at' => now()->subDays(4)])->sole();
        $named = ($this->flats)(1, ['district' => null, 'description' => 'Здам квартиру в Аркадії', 'published_at' => now()->subDays(3)])->sole();
        ($this->flats)(1, ['district' => null, 'description' => 'Поруч Аркадія', 'published_at' => now()->subDays(2)]);

        ($this->show)();

        expect(($this->chosen)())->toBe([...array_reverse($this->exact), $named->id, $nearby->id]);
    });

    it('looks at the number of the house where the houses around are not trusted without it', function () {
        $this->search->places()->sole()->place->forceFill(['neighbour_trust' => NeighbourTrust::WithHouse])->save();
        Listing::whereKey($this->unsure)->delete();
        $elsewhere = ['district' => null, 'nearby_districts' => ['districts' => [['Таїрова'], ['Таїрова'], ['Таїрова']], 'boroughs' => []], 'street' => 'вул. Канатна'];
        ($this->flats)(1, ['address' => 'вул. Канатна, 1', ...$elsewhere]);
        $withoutHouse = ($this->flats)(1, ['address' => 'вул. Канатна', ...$elsewhere])->sole();

        ($this->show)();

        expect(($this->chosen)())->toBe([...array_reverse($this->exact), $withoutHouse->id]);
    });

    it('leaves the others for the next page', function () {
        ($this->show)();
        $this->search->refresh()->update(['remaining' => ShowResults::PAGE]);
        ($this->show)();

        expect(($this->chosen)())->toBe([...array_reverse($this->exact), ...array_reverse($this->unsure)]);
    });

    it('keeps the newest first when the person has named no place', function () {
        $this->search->places()->delete();

        ($this->show)();

        expect(($this->chosen)())->toBe([...array_reverse($this->unsure), end($this->exact)]);
    });
});

describe('when the person looks near a place', function () {
    beforeEach(function () {
        ($this->site)();
        // Metres to the north and to the east of the park, in the degrees of Odesa
        $at = fn (int $north, int $east): array => [46.48 + $north / 111_320, 30.72 + $east / 76_660];
        $this->at = fn (int $north, int $east): array => array_combine(['latitude', 'longitude'], $at($north, $east));
        $place = fn (string $name, PlaceKind $kind, array ...$line) => tap(
            Place::factory()->for($this->city)->create(['name' => $name, 'kind' => $kind, 'shape' => new Shape([$line])]),
            fn (Place $place) => $place->addName($name),
        );
        $this->park = $place('Парк Перемоги', PlaceKind::Landmark, $at(0, 0));
        // It goes past the park, and both its ends are far
        $place('Довга вулиця', PlaceKind::Street, $at(300, -4000), $at(300, 4000));
        // All of it is a little further than a kilometre
        $place('Сусідня вулиця', PlaceKind::Street, $at(1200, -300), $at(1200, 300));
        $this->wants = fn (array $place) => $this->search->places()->create(['kind' => PlaceKind::Landmark, 'mention' => 'там', 'wanted' => true, 'radius' => 1000, ...$place]);
        // The newest is the last
        $this->flat = fn (string $street, ?array $at) => ($this->flats)(1, [
            'street' => $street, 'published_at' => now()->subDays(30)->addMinutes(Listing::count()), ...($at === null ? [] : ($this->at)(...$at)),
        ])->sole()->id;
        $this->sent = fn (): array => $this->search->decisions()->whereNotNull('sent_at')->orderBy('id')->pluck('listing_id')->all();
        $this->more = function (): array {
            $this->search->refresh()->update(['remaining' => ShowResults::PAGE]);

            return ($this->show)();
        };
    });

    it('goes through all that suits and stops, however many flats are at the other end of the street', function (array $place) {
        ($this->wants)($place);
        $near = array_map(fn (int $east) => ($this->flat)('Довга вулиця', [300, $east]), range(0, 700, 100));
        // They are newer, and there are more of them than on a page
        array_map(fn (int $east) => ($this->flat)('Довга вулиця', [300, $east]), range(2000, 3500, 250));

        expect(($this->show)())->toBe(['Надіслав 5, лишилося 3.'])
            ->and(($this->more)())->toBe(['Надіслав 3, більше варіантів зараз немає. Щойно з’являться, надішлю їх сюди.'])
            ->and(($this->more)())->toBe([NOTHING])
            // Each of them once, the newest first
            ->and(($this->sent)())->toBe(array_reverse($near))
            ->and($this->sender->sent)->toHaveCount(8);
    })->with([
        'a landmark' => [fn () => ['place_id' => $this->park->id]],
        'a point on the map' => [fn () => ['kind' => PlaceKind::Point, 'shape' => Shape::point(46.48, 30.72)]],
    ]);

    it('does not lose a house that is near when all of its street is not', function () {
        ($this->wants)(['place_id' => $this->park->id]);
        $house = ($this->flat)('Сусідня вулиця', [900, 0]);

        expect(($this->show)())->toBe(['Надіслав 1, більше варіантів зараз немає. Щойно з’являться, надішлю їх сюди.'])
            ->and(($this->sent)())->toBe([$house]);
    });

    it('sends the flats without a point after those that are surely near', function () {
        ($this->wants)(['place_id' => $this->park->id]);
        $near = ($this->flat)('Довга вулиця', [300, 0]);
        // Newer, but the site does not say at which end they are, or where the street is
        $unsure = [($this->flat)('Довга вулиця', null), ($this->flat)('Нова вулиця', null)];

        ($this->show)();

        expect(($this->sent)())->toBe([$near, ...array_reverse($unsure)]);
    });

    it('takes the same flats as the filter does', function (array $place) {
        ($this->wants)(['place_id' => $this->park->id, ...$place]);
        foreach (['Довга вулиця', 'Сусідня вулиця', 'Нова вулиця'] as $street) {
            foreach ([null, [300, 0], [900, 0], [300, 3000], [5000, 0]] as $at) {
                ($this->flat)($street, $at);
            }
        }
        $filter = app(FieldFilter::class);
        $suits = Listing::with('city')->get()->filter(fn (Listing $flat) => $filter->check($this->search, $flat)->passes())->values()->modelKeys();

        // Not a page more: a flat that does not suit would take the place of one that does
        for ($page = 0; $page < ceil(count($suits) / ShowResults::PAGE); $page++) {
            ($this->more)();
        }

        expect(($this->sent)())->toEqualCanonicalizing($suits)
            ->and($suits)->not->toBeEmpty()->not->toHaveCount(15);
    })->with([
        'up to a kilometre' => [[]],
        'up to three' => [['radius' => 3000]],
        'not near it' => [['wanted' => false]],
    ]);
});

it('does not promise flats when there are none', function () {
    ($this->site)();

    expect(($this->show)())->toBe([NOTHING])
        ->and($this->search->refresh()->remaining)->toBe(0);
});

it('takes a city that has not been read for days for one it still collects', function () {
    ($this->site)();
    $old = ($this->flats)(3, ['last_checked_at' => now()->subDays(3)]);

    // nothing to show yet, and the page is not over
    expect(($this->show)())->toBe([])
        ->and($this->search->refresh()->remaining)->toBe(5);

    // the page is not over yet, so there is only a card
    $old[0]->update(['last_checked_at' => now()]);
    expect(($this->show)())->toBe([])
        ->and($this->sender->sent)->toHaveCount(1)
        ->and($this->search->refresh()->remaining)->toBe(4);

    // how many there will be nobody knows until the city is read
    ($this->flats)(6);
    expect(($this->show)())->toBe(['Ще збираю оголошення в цьому місті. Щоб отримати наступні варіанти, натисніть «Ще».'])
        ->and($this->sender->sent)->toHaveCount(5)
        ->and($this->search->refresh()->remaining)->toBe(0);
});

it('does not wait for a card that cannot be read', function () {
    ($this->site)();
    ($this->flats)(1, ['status' => 'pending', 'last_checked_at' => null, 'check_failures' => 3]);

    expect(($this->show)())->toBe([NOTHING]);
});

describe('while the city is being read', function () {
    beforeEach(function () {
        ($this->site)();
        // One card is always left to read
        $this->unread = ($this->flats)(1, ['status' => 'pending', 'last_checked_at' => null])->sole();
        $this->search->update(['price_max' => 10000]);
        // It is too expensive on the first pass
        $this->old = ($this->flats)(1, ['price' => 20000, 'last_checked_at' => now()->subHour()])->sole();
        ($this->show)();
        $this->travel(1)->minutes();
        // An old card is read once more before it is sent, so not the cards but what the search has chosen
        $this->chosen = fn (): array => $this->search->decisions()->pluck('listing_id')->all();
    });

    it('looks only at the cards read since it has looked at all of them', function () {
        // Nobody has read the card again, so the search does not look at it: this shows that the pass is short
        $this->old->update(['price' => 5000]);
        [$new] = ($this->flats)(1, ['price' => 5000]);

        ($this->show)();

        expect(($this->chosen)())->toBe([$new->id])
            ->and($this->search->refresh()->remaining)->toBe(4);
    });

    it('does not miss a card that was being saved at that moment', function () {
        [$new] = ($this->flats)(1, ['price' => 5000, 'last_checked_at' => now()->subSeconds(90)]);

        ($this->show)();

        expect(($this->chosen)())->toBe([$new->id]);
    });

    it('looks at all of them once an hour', function () {
        $this->old->update(['price' => 5000]);
        $this->travel(1)->hours();

        ($this->show)();

        expect(($this->chosen)())->toBe([$this->old->id]);
    });

    it('looks at all of them before it says that there is nothing', function () {
        $this->old->update(['price' => 5000]);
        $this->unread->update(['status' => 'inactive']);

        ($this->show)();

        expect(($this->chosen)())->toBe([$this->old->id])
            ->and($this->search->refresh()->remaining)->toBe(0);
    });

    it('looks at all of them for the next page', function () {
        $this->travel(1)->hours();
        ($this->flats)(7, ['price' => 5000, 'last_checked_at' => now()->subMinutes(30)]);
        ($this->show)();
        expect($this->search->refresh()->remaining)->toBe(0);

        $this->travel(5)->minutes();
        $this->search->update(['remaining' => ShowResults::PAGE]);
        ($this->show)();

        expect(($this->chosen)())->toHaveCount(7);
    });

    it('looks at all of them when the search has changed', function () {
        $this->search->update(['price_max' => 30000, 'started_at' => now()]);

        ($this->show)();

        expect(($this->chosen)())->toBe([$this->old->id]);
    });
});

it('ends the page where the bot keeps no listings of the city', function () {
    ($this->site)(SourceName::Olx, isRead: false);

    expect(($this->show)())->toBe([NOTHING])
        ->and($this->search->refresh()->remaining)->toBe(0);
});

it('tells that it has started to look, as the cards take a few minutes', function () {
    ($this->site)();
    ($this->flats)(1);
    $this->search->update(['status' => SearchStatus::Paused]);

    press("search:resume:{$this->search->id}")->assertReply('sendMessage', ['text' => CHECKING], 2);
});

it('tells at once that the city is still being read', function (string $button, SearchStatus $status, int $index) {
    ($this->site)(isRead: false);
    $this->search->update(['status' => $status]);

    press("search:{$button}:{$this->search->id}")->assertReply('sendMessage', ['text' => COLLECTING], $index);
})->with([
    'more' => ['more', SearchStatus::Active, 1],
    'resume' => ['resume', SearchStatus::Paused, 2],
]);

describe('the message after a page', function () {
    beforeEach(function () {
        // Five flats of a page, and what has become of each: sent, waits for the model or a check, breaks a wish
        $this->page = fn (string ...$outcomes) => array_map(fn (string $outcome) => Decision::factory()->for($this->search)->create([
            'listing_id' => ($this->flats)(1)->sole()->id,
            'sent_at' => $outcome === 'sent' ? now() : null,
            'status' => $outcome === 'rejected' ? DecisionStatus::Rejected : DecisionStatus::Approved,
        ])->listing_id, $outcomes);
        $this->job = fn (array $listings, int $left = 265, bool $isCollecting = false) => (new TellResults(
            $this->search, $listings, $left, $isCollecting, $this->search->started_at->getTimestamp(),
        ))->withFakeQueueInteractions();
    });

    it('says what has come of it', function (array $outcomes, int $left, bool $isCollecting, string $text, bool $hasMore) {
        $bot = telegramAnswers();

        ($this->job)(($this->page)(...$outcomes), $left, $isCollecting)->handle($bot);

        $bot->assertRaw(fn ($request) => $request->getRaw('text') === $text
            && buttonsIn($request) === ($hasMore ? ['Ще' => "search:more:{$this->search->id}"] : []));
    })->with([
        'one breaks a wish' => [['sent', 'sent', 'rejected', 'sent', 'sent'], 265, false, 'Надіслав 4, лишилося 265.', true],
        'the last ones' => [['sent', 'sent'], 0, false, 'Надіслав 2, більше варіантів зараз немає. Щойно з’являться, надішлю їх сюди.', false],
        'none of them suits' => [['rejected', 'rejected'], 265, false, 'Перевірив кілька варіантів, жоден не підійшов. Лишилося 265.', true],
        'none, and there are no more' => [['rejected'], 0, false, NOTHING, false],
        'nothing at all' => [[], 0, false, NOTHING, false],
        'the city is being read' => [['sent'], 0, true, 'Ще збираю оголошення в цьому місті. Щоб отримати наступні варіанти, натисніть «Ще».', true],
    ]);

    it('waits for every card, but not forever', function () {
        $listings = ($this->page)('sent', 'waits', 'rejected');
        $bot = telegramAnswers();
        $job = ($this->job)($listings);

        $job->handle($bot);
        $job->assertReleased(TellResults::LOOK_AGAIN_SECONDS);
        $bot->assertNoReply();

        // a card that cannot be read may take hours
        $this->travel(TellResults::WAIT_MINUTES)->minutes();
        $job->handle($bot);
        $bot->assertReplyText('Надіслав 1, лишилося 265.');
    });

    it('does not say that nothing suits when it could not check', function (int $left, array $buttons) {
        $job = ($this->job)(($this->page)('waits', 'rejected'), $left);
        $this->travel(TellResults::WAIT_MINUTES)->minutes();

        $job->handle($bot = telegramAnswers());

        $bot->assertRaw(fn ($request) => str_starts_with($request->getRaw('text'), 'Ще перевіряю ці варіанти')
            && array_keys(buttonsIn($request)) === $buttons);
    })->with([[265, ['Ще']], [0, []]]);

    it('does not wait for a card of another page', function () {
        ($this->page)('waits');

        ($this->job)(($this->page)('sent'))->handle($bot = telegramAnswers());

        $bot->assertReplyText('Надіслав 1, лишилося 265.');
    });

    it('is not sent when the search has changed meanwhile', function (array $change) {
        $job = ($this->job)(($this->page)('sent'));
        $this->search->update($change);

        $job->handle($bot = telegramAnswers());

        $bot->assertNoReply();
        $job->assertNotReleased();
    })->with([
        'other conditions' => [fn () => ['started_at' => now()->addMinute()]],
        'paused' => [['status' => SearchStatus::Paused]],
    ]);

    it('is tried again alone when Telegram fails', function () {
        $job = ($this->job)(($this->page)('sent'));

        $job->handle(telegramAnswers(refusal(429, 'Too Many Requests', ['retry_after' => 17])));
        $job->assertReleased(17);

        $job->handle($bot = telegramAnswers());
        $bot->assertReplyText('Надіслав 1, лишилося 265.');
    });

    it('waits while Telegram cannot be reached', function () {
        $job = ($this->job)(($this->page)('sent'));

        $job->handle(telegramAnswers(new ConnectException('Could not connect', new Request('POST', 'sendMessage'))));

        $job->assertReleased(60);
    });

    it('does not come before the cards that wait for Telegram', function () {
        ($this->site)();
        $listings = ($this->page)('sent', 'waits');
        $job = ($this->job)($listings);
        $this->travel(TellResults::WAIT_MINUTES)->minutes();
        // Telegram has just come back: one card is here, the other is a few minutes from its next try
        (new SendCard(Decision::whereNull('sent_at')->sole()))->withFakeQueueInteractions()->handle(new FakeCardSender(new TelegramDown));

        $job->handle($bot = telegramAnswers());
        $job->assertReleased(TellResults::LOOK_AGAIN_SECONDS);
        $bot->assertNoReply();

        Decision::whereNull('sent_at')->update(['sent_at' => now()]);
        $job->handle($bot);
        $bot->assertReplyText('Надіслав 2, лишилося 265.');
    });

    it('does not wait long for one card Telegram cannot take', function () {
        ($this->site)();
        $job = ($this->job)(($this->page)('sent', 'waits'));
        $this->travel(TellResults::WAIT_MINUTES)->minutes();
        (new SendCard(Decision::whereNull('sent_at')->sole()))->withFakeQueueInteractions()->handle(new FakeCardSender(new TelegramDown(unanswered: 5)));

        $job->handle($bot = telegramAnswers());

        $bot->assertReplyText('Надіслав 1, лишилося 265.');
    });

    it('remembers that the bot is blocked', function () {
        ($this->job)(($this->page)('sent'))->handle(telegramAnswers(refusal(403, 'Forbidden: bot was blocked by the user')));

        expect($this->search->user->refresh()->bot_blocked_at)->not->toBeNull();
    });
});

it('sends the cards first when the jobs go through the queue', function () {
    config(['queue.default' => 'database']);
    ($this->site)();
    ($this->flats)(7);
    $bot = telegramAnswers();
    ShowResults::dispatch($this->search->id);

    $cards = null;
    for ($i = 0; $i < 30 && $cards === null; $i++) {
        $this->artisan('queue:work', ['--once' => true, '--sleep' => 0]);
        $this->travel(1)->second();
        $cards = $bot->getRequestHistory() === [] ? null : count($this->sender->sent);
    }

    expect($cards)->toBe(5);
    $bot->assertReplyText('Надіслав 5, лишилося 2.');
});
