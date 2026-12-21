<?php

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('runs on its own MariaDB database', function () {
    expect(DB::connection()->getDriverName())->toBe('mariadb')
        ->and(DB::scalar('select database()'))->toBe('rent_radar_test');
});

it('blocks real network requests', function () {
    Http::get('https://example.com');
})->throws(StrayRequestException::class);
