<?php

use App\Enums\SourceName;
use App\Jobs\ShowResults;
use App\Models\Search;
use App\Services\Sources\SourceCheck;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// Cron runs schedule:run every minute, in development as on the hosting, and it runs the commands one
// after another. Only the polls go in the background: they take up to 30 seconds, and the queue does its
// jobs meanwhile. Each site has a process of its own, so one that hangs does not take the time of the
// others. A run may last longer when a site is slow: then the lock keeps the next one from starting the
// same command twice. A command that hangs holds it for five minutes at most.
foreach (SourceName::cases() as $source) {
    Schedule::command("feeds:poll {$source->value}")->everyMinute()->withoutOverlapping(5)->runInBackground();
}

// Searches that wait for a page: a new one, one after «Ще», one in a city that is still being read
Schedule::call(function () {
    foreach (Search::active()->where('remaining', '>', 0)->pluck('id') as $id) {
        ShowResults::dispatch($id);
    }
})->name('searches:show')->everyMinute();

// The bank sets a rate once a day; asking more often picks it up soon after a failure
Schedule::command('rates:refresh')->hourly();

// A city that is being read for the first time names new districts all the time
Schedule::command('places:add-districts')->hourly()->withoutOverlapping(5);

Schedule::command('health:check')->everyTenMinutes()->withoutOverlapping(5);

// They are kept to be looked at, but not for good
Schedule::command('queue:prune-failed --hours=336')->daily();

// At night, when there are few new listings
Schedule::command('listings:prune')->dailyAt('04:30')->timezone('Europe/Kyiv')->withoutOverlapping(30);

// After the old listings are gone, over those that are left
Schedule::command('places:check-neighbours')->dailyAt('04:40')->timezone('Europe/Kyiv')->withoutOverlapping(30);

// Nothing else does: an expired record is deleted only when somebody asks for it by its name, and the
// counters of card reads have a new name every minute
Schedule::call(fn () => DB::table('cache')->where('expiration', '<', now()->getTimestamp())->delete())
    ->name('cache:prune')->dailyAt('04:45')->timezone('Europe/Kyiv');

if (app()->isProduction()) {
    Schedule::call(app(SourceCheck::class))->name('sources:availability')
        ->everyMinute()->withoutOverlapping(5);
}

// The hosting has no permanent processes: the worker leaves before the next minute, and cron starts it
// again. It does not stop when the queue is empty, as the poll adds jobs all the time. The last one here,
// so that the rest do not wait for it, and there is one worker: two could pay the model for the same
// listing twice and write to one chat faster than Telegram allows
Schedule::command('queue:work --max-time=50')->everyMinute()->withoutOverlapping(5);
