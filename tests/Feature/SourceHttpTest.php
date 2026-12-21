<?php

use App\Sources\SourceHttp;

it('gives up on a site after 15 seconds and asks for JSON', function () {
    $options = app(SourceHttp::class)->request()->getOptions();

    expect($options['timeout'])->toBe(15)
        ->and($options['headers']['Accept'])->toBe('application/json');
});
