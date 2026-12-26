<?php

use App\Jobs\AnswerWishes;
use App\Jobs\SendCard;
use App\Matching\SearchStatus;
use App\Models\Decision;
use App\Models\SearchCriterion;
use App\Questions\ListingReader;
use App\Telegram\CardSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeCardSender;
use Tests\Fakes\FakeListingReader;

// A person pauses or deletes the search while its listings are already in the queue

it('does not send a card of a paused search', function () {
    app()->instance(CardSender::class, $sender = new FakeCardSender);
    $decision = Decision::factory()->create();
    $decision->search->update(['status' => SearchStatus::Paused]);

    SendCard::dispatch($decision);

    expect($sender->sent)->toBe([])
        ->and($decision->refresh()->sent_at)->toBeNull();
});

it('does not pay a model for a paused search', function () {
    Queue::fake();
    app()->instance(ListingReader::class, $reader = new FakeListingReader);
    $decision = Decision::factory()->create();
    SearchCriterion::factory()->create(['search_id' => $decision->search_id]);
    $decision->search->update(['status' => SearchStatus::Paused]);

    app()->call([new AnswerWishes($decision), 'handle']);

    expect($reader->text)->toBeNull();
    Queue::assertNothingPushed();
});

it('drops the jobs of a deleted search without a failure', function (string $job) {
    app()->instance(CardSender::class, $sender = new FakeCardSender);
    $decision = Decision::factory()->create();
    $job::dispatch($decision)->onConnection('database');
    $decision->search->delete();

    // The worker stops at 128 MB by itself, and all the tests before it are in the same process
    $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--memory' => 512])->assertSuccessful();

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and($sender->sent)->toBe([]);
})->with([AnswerWishes::class, SendCard::class]);
