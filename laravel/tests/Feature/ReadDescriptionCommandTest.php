<?php

use App\Contracts\DescriptionReader;
use App\Enums\Answer;
use App\Enums\EuroTwoRoomChoice;
use App\Exceptions\ModelFailed;
use App\Services\Descriptions\DescribedWish;
use App\Services\Descriptions\MentionedPlace;
use Tests\Fakes\FakeDescriptionReader;

it('prints how the model has understood the person', function () {
    app()->instance(DescriptionReader::class, new FakeDescriptionReader(FakeDescriptionReader::description(
        priceMax: 15000, roomsMin: 2, roomsMax: 2, euroTwoRoom: EuroTwoRoomChoice::Reject, floorMax: 10, notLastFloor: true,
        places: [new MentionedPlace('район Сахарова', 'посёлок Котовского', wanted: true), new MentionedPlace('Черёмушки', null, wanted: false)],
        wishes: [new DescribedWish('Без комісії', 4, 'Чи треба платити комісію?', Answer::No, required: false)],
        unclear: ['уютная'],
    )));

    $this->artisan('descriptions:read', ['text' => 'двушка'])
        ->expectsTable(['Condition', 'Value'], [
            ['is a search', 'yes'],
            ['housing', 'flat'],
            ['cities', 'Одеса'],
            ['price', '..15000 UAH'],
            ['rooms', '2..2'],
            ['euro two-room', 'reject'],
            ['floor', '..10, not the last'],
            ['area', 'any'],
            ['places', 'район Сахарова (посёлок Котовского); not Черёмушки'],
            ['unclear', 'уютная'],
        ])
        ->expectsTable(['Wish', 'Question', 'Wanted', 'Required', 'Known'], [
            ['Без комісії', 'Чи треба платити комісію?', 'no', 'no', 4],
        ])
        ->expectsOutputToContain('gpt-6-luna: 1000 tokens in, 200 out, $0.00020')
        ->assertSuccessful();
});

it('explains what went wrong', function (array $options, string $message) {
    app()->instance(DescriptionReader::class, new FakeDescriptionReader(new ModelFailed('The model is overloaded.')));

    $this->artisan('descriptions:read', ['text' => 'двушка'] + $options)
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'no such model' => [['--model' => 'some-model'], 'No model some-model'],
    'the model failed' => [[], 'The model is overloaded.'],
]);
