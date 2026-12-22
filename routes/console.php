<?php

use Illuminate\Support\Facades\Schedule;

// Cron runs schedule:run every minute, in development as on the hosting.
// A poll that hangs keeps the lock for five minutes at most.
Schedule::command('feeds:poll')->everyMinute()->withoutOverlapping(5);

// The bank sets a rate once a day; asking more often picks it up soon after a failure
Schedule::command('rates:refresh')->hourly();
