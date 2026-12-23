<?php

use App\Ai\ModelFailed;
use App\Ai\ModelUsage;
use App\Descriptions\DescribedWish;
use App\Descriptions\Description;
use App\Descriptions\DescriptionReader;
use App\Descriptions\Housing;
use App\Descriptions\MentionedPlace;
use App\Matching\EuroTwoRoomChoice;
use App\Money\Currency;
use App\Questions\Answer;

function readerThatGives(Description|ModelFailed $result): DescriptionReader
{
    return new class($result) implements DescriptionReader
    {
        public function __construct(private Description|ModelFailed $result) {}

        public function read(string $text, ?string $model = null): Description
        {
            return $this->result instanceof Description ? $this->result : throw $this->result;
        }
    };
}

it('prints how the model has understood the person', function () {
    app()->instance(DescriptionReader::class, readerThatGives(new Description(
        isSearch: true, housing: Housing::Flat, cities: ['Одеса'],
        priceMax: 15000, currency: Currency::Uah,
        roomsMin: 2, roomsMax: 2, euroTwoRoom: EuroTwoRoomChoice::Reject,
        floorMin: null, floorMax: 10, notLastFloor: true, areaMin: null, areaMax: null,
        places: [new MentionedPlace('район Сахарова', 'посёлок Котовского', wanted: true), new MentionedPlace('Черёмушки', null, wanted: false)],
        wishes: [new DescribedWish('Без комісії', 4, 'Чи треба платити комісію?', Answer::No, required: false)],
        unclear: ['уютная'],
        usage: new ModelUsage('gpt-6-luna', 1000, 200),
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
    app()->instance(DescriptionReader::class, readerThatGives(new ModelFailed('The model is overloaded.')));

    $this->artisan('descriptions:read', ['text' => 'двушка'] + $options)
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'no such model' => [['--model' => 'some-model'], 'No model some-model'],
    'the model failed' => [[], 'The model is overloaded.'],
]);
