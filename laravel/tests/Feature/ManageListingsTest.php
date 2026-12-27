<?php

use App\Enums\Answer;
use App\Enums\DecisionStatus;
use App\Enums\SourceName;
use App\Filament\Resources\Criteria\Pages\ListCriteria;
use App\Filament\Resources\Feeds\FeedResource;
use App\Filament\Resources\Feeds\Pages\ListFeeds;
use App\Filament\Resources\Listings\Pages\ListListings;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Widgets\TodayWidget;
use App\Models\Admin;
use App\Models\City;
use App\Models\Criterion;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\ListingAnswer;
use App\Models\ModelCall;
use App\Models\Search;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

// The sites, what they gave, why it did not come to somebody, and the questions of the model

beforeEach(function () {
    $this->actingAs(Admin::factory()->create());
    $this->city = City::factory()->create();
});

it('turns a site off, changes how often it is read and reads it at once', function () {
    $feed = $this->city->feeds()->create(['source' => SourceName::Olx, 'params' => []]);
    $feed->forceFill(['next_poll_at' => now()->addMinutes(5)])->save();

    $page = Livewire::test(ListFeeds::class)
        ->callAction(TestAction::make('poll')->table($feed))
        ->callAction(TestAction::make('edit')->table($feed), ['interval_minutes' => 15]);
    expect($feed->refresh()->only('next_poll_at', 'interval_minutes'))->toBe(['next_poll_at' => null, 'interval_minutes' => 15]);

    $page->call('updateTableColumnState', 'enabled', (string) $feed->id, false);
    expect($feed->refresh()->enabled)->toBeFalse();
});

it('shows which sites do not answer', function () {
    $feed = $this->city->feeds()->create(['source' => SourceName::Olx, 'params' => []]);
    // an old error of a site that works again is of no interest
    $feed->forceFill(['last_error' => 'RequestException: 403'])->save();
    Livewire::test(ListFeeds::class)->assertDontSee('RequestException: 403');
    expect(FeedResource::getNavigationBadge())->toBeNull();

    $feed->forceFill(['failures' => 3])->save();
    Livewire::test(ListFeeds::class)->assertSee('RequestException: 403');
    expect(FeedResource::getNavigationBadge())->toBe('1');
});

it('tells why a listing has not come to each person', function () {
    Carbon::setTestNow('2026-12-26 10:00');
    $listing = Listing::factory()->for($this->city)->create(['price' => 12000, 'rooms' => 2]);
    $search = fn (string $name, array $fields = []) => Search::factory()->for($this->city)->for(User::factory()->state(['name' => $name]))->create($fields);
    $decide = fn (Search $search, array $fields) => Decision::factory()->for($search)->for($listing)->create($fields);
    $decide($search('Олена'), ['sent_at' => now()]);
    $decide($search('Ігор'), ['status' => DecisionStatus::Rejected, 'reason' => 'Можна з котом: «без тварин»']);
    $decide($search('Марія'), []);
    $search('Петро', ['price_max' => 10000, 'rooms_min' => 3]);
    $search('Ганна');
    // it was not looking then
    $search('На паузі', ['status' => 'paused']);
    Search::factory()->create();

    Livewire::test(ListListings::class)
        ->mountAction(TestAction::make('why')->table($listing))
        ->assertMountedActionModalSee([
            'Олена: картку надіслано 26.12 12:00',
            'Ігор: відсіяно за побажаннями. Можна з котом: «без тварин»',
            'Марія: підійшло, картка в черзі',
            'Петро: не підійшло: ціна, кімнати',
            'Ганна: підійшло, але картка вже була з іншого сайту або пошук створено пізніше',
        ])
        ->assertMountedActionModalDontSee('На паузі');
});

it('finds listings by what became of them', function () {
    [$sent, $rejected, $nobody] = Listing::factory(3)->for($this->city)->create();
    Decision::factory()->for($sent)->create(['sent_at' => now()]);
    Decision::factory()->for($rejected)->create(['status' => DecisionStatus::Rejected]);

    $page = Livewire::test(ListListings::class);

    foreach (['sent' => $sent, 'rejected' => $rejected, 'nobody' => $nobody] as $result => $listing) {
        $page->filterTable('result', $result)->assertCanSeeTableRecords([$listing])->assertCountTableRecords(1);
    }
});

it('joins two questions and pays for nothing again', function () {
    [$other, $same] = Criterion::factory(2)->create();
    $search = fn (Criterion ...$criteria) => tap(Search::factory()->create(), function (Search $search) use ($criteria) {
        foreach ($criteria as $criterion) {
            $search->wishes()->create(['criterion_id' => $criterion->id, 'wish' => 'Кіт', 'expected' => Answer::Yes, 'required' => true]);
        }
    });
    [$one, $both] = [$search($same), $search($same, $other)];
    [$first, $second] = Listing::factory(2)->create();
    $answer = fn (Listing $listing, Criterion $criterion, Answer $answer) => ListingAnswer::create(['listing_id' => $listing->id, 'criterion_id' => $criterion->id, 'answer' => $answer, 'quote' => 'так']);
    $answer($first, $same, Answer::Yes);
    $answer($second, $same, Answer::Yes);
    $answer($second, $other, Answer::No);

    Livewire::test(ListCriteria::class)->callAction(TestAction::make('merge')->table($same), ['into' => $other->id])->assertHasNoActionErrors();

    expect(Criterion::pluck('id')->all())->toBe([$other->id])
        ->and($one->wishes()->sole()->criterion_id)->toBe($other->id)
        ->and($both->wishes()->sole()->criterion_id)->toBe($other->id)
        // where both were answered, the one that stays is right
        ->and(ListingAnswer::orderBy('listing_id')->get()->map(fn (ListingAnswer $answer) => $answer->answer)->all())->toBe([Answer::Yes, Answer::No]);
});

it('counts the day', function () {
    [$sent, $rejected] = Listing::factory(3)->create();
    Decision::factory(2)->for($sent)->create(['sent_at' => now()]);
    Decision::factory()->for($rejected)->create(['status' => DecisionStatus::Rejected]);
    Listing::factory()->create(['created_at' => now()->subDays(2)]);
    ModelCall::factory()->create(['cost' => 3000]);

    Livewire::test(TodayWidget::class)
        ->assertSeeInOrder(['Знайдено оголошень', '3', 'Підійшли комусь за умовами', '2', 'Відсіяно за побажаннями', '1', 'Надіслано карток', '2', 'Витрати на модель', '$0.0030', 'на картку за 30 днів: $0.0015', 'Помилок на 100 карток', '0']);
});

it('shows what the model has cost for each person', function () {
    $user = User::factory()->create();
    ModelCall::factory()->create(['cost' => 600])->users()->attach($user, ['cost' => 200]);
    ModelCall::factory()->create(['cost' => 600, 'created_at' => now()->subDays(31)])->users()->attach($user, ['cost' => 600]);

    Livewire::test(ListUsers::class)->assertTableColumnFormattedStateSet('spent', '$0.0002', $user);
});
