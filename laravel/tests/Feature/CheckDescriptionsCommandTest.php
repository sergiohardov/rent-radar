<?php

use App\Enums\PlaceKind;
use App\Exceptions\ModelFailed;
use App\Services\Descriptions\MentionedPlace;
use Tests\Fakes\FakeDescriptionReader;

it('says what the model has read wrong', function () {
    // "Одеса, в километре от Сахарова"
    modelUnderstands(FakeDescriptionReader::description(places: [new MentionedPlace('Сахаров', null, true, PlaceKind::Street)]));

    $this->artisan('descriptions:check --only=near-street')
        ->expectsOutput('near-street: places is ["street Сахаров"], expected ["street Сахарова 1000"]')
        ->expectsOutputToContain('0 of 1 are right')
        ->assertFailed();
});

it('reads corrections one after another, as the bot does', function () {
    // "Двушка в Одессе до 10 этажа, до 15 тысяч", then "до 17"
    $reader = modelUnderstands(
        FakeDescriptionReader::description(priceMax: 15000),
        FakeDescriptionReader::description(priceMax: 17000, floorMax: 10, roomsMin: 2),
    );

    $this->artisan('descriptions:check --only=bare-number-price')->expectsOutputToContain('1 of 1 are right')->assertSuccessful();

    expect($reader->texts[1])->toBe("Двушка в Одессе до 10 этажа, до 15 тысяч\nВиправлення: до 17")
        ->and($reader->currents[1]->priceMax)->toBe(15000);
});

it('does not stop at a failure of the model', function () {
    modelUnderstands(new ModelFailed('The model is overloaded.'));

    $this->artisan('descriptions:check --only=euro')
        ->expectsOutput('euro: The model is overloaded.')
        ->expectsOutputToContain('0 of 1 are right')
        ->assertFailed();
});
