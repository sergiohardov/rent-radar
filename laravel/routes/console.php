<?php

use App\Services\Sources\SourceCheck;
use Illuminate\Support\Facades\Schedule;

// Cron runs schedule:run every minute, in development as on the hosting, and it runs
// the commands one after another. The poll takes up to 30 seconds, then the queue up to 25
// checks what the poll has saved, so a new listing does not wait for the next minute.
// A run may still last longer when a site is slow: then the lock keeps the next one from
// starting the same command twice. A command that hangs holds it for five minutes at most.
Schedule::command('feeds:poll')->everyMinute()->withoutOverlapping(5);

// The hosting has no permanent processes: the worker empties the queue and exits.
// What it has no time for waits in the database
Schedule::command('queue:work --stop-when-empty --max-time=25')->everyMinute()->withoutOverlapping(5);

// The bank sets a rate once a day; asking more often picks it up soon after a failure
Schedule::command('rates:refresh')->hourly();

// After the poll and the queue, so that it sees what they have come to
Schedule::command('health:check')->everyTenMinutes()->withoutOverlapping(5);

// They are kept to be looked at, but not for good
Schedule::command('queue:prune-failed --hours=336')->daily();

// At night, when there are few new listings
Schedule::command('listings:prune')->dailyAt('04:30')->timezone('Europe/Kyiv')->withoutOverlapping(30);

if (app()->isProduction()) {
    Schedule::call(app(SourceCheck::class))->name('sources:availability')
        ->everyMinute()->withoutOverlapping(5);
}
