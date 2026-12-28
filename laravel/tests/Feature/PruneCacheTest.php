<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

it('deletes at night what has expired in the cache, and nothing else', function () {
    $cache = Cache::store('database');
    $cache->put('expired', 1, now()->addMinute());
    $cache->put('fresh', 1, now()->addHours(3));
    $cache->forever('for good', 1);
    $this->travel(1)->hours();

    collect(app(Schedule::class)->events())->sole(fn (Event $event) => $event->description === 'cache:prune')->run(app());

    expect(DB::table('cache')->count())->toBe(2)
        ->and($cache->get('fresh'))->toBe(1)
        ->and($cache->get('for good'))->toBe(1);
});
