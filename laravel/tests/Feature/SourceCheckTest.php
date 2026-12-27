<?php

use App\Services\Sources\SourceCheck;
use Illuminate\Support\Facades\Http;

it('checks both sites once and publishes only availability', function () {
    Http::fake([
        '*searchEngine*' => Http::response(['items' => [13]]),
        '*realty/data*' => Http::response(['realty_id' => 13, 'description' => 'private']),
        '*flatfy*' => Http::response('unavailable', 403),
    ]);

    $this->getJson('/up/sources')->assertExactJson(['checked_at' => null]);
    Http::assertNothingSent();
    app()->call(new SourceCheck);
    app()->call(new SourceCheck);
    $this->getJson('/up/sources')->assertOk()->assertJson(['dimria' => true, 'lun' => false])
        ->assertJsonCount(3)->assertDontSee('private');
    Http::assertSentCount(3);
});
