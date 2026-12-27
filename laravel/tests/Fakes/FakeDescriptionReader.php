<?php

namespace Tests\Fakes;

use App\Ai\ModelUsage;
use App\Contracts\DescriptionReader;
use App\Enums\Currency;
use App\Enums\EuroTwoRoomChoice;
use App\Enums\Housing;
use App\Exceptions\ModelFailed;
use App\Models\ModelCall;
use App\Models\User;
use App\Services\Descriptions\Description;

/**
 * Gives the results it was made with, one for each call, and remembers the texts it was shown.
 */
final class FakeDescriptionReader implements DescriptionReader
{
    /** @var list<string> */
    public array $texts = [];

    /** @var list<Description|null> what the texts correct */
    public array $currents = [];

    /** @var list<Description|ModelFailed> */
    private array $results;

    public function __construct(Description|ModelFailed ...$results)
    {
        $this->results = array_values($results);
    }

    public function read(string $text, ?User $user = null, ?string $model = null, ?Description $current = null): Description
    {
        $this->texts[] = $text;
        $this->currents[] = $current;
        $result = array_shift($this->results) ?? new ModelFailed('Nothing more to say.');
        // As the real one does: the limits count by it
        ModelCall::factory()->create(['user_id' => $user?->id, 'failed' => $result instanceof ModelFailed]);

        return $result instanceof Description ? $result : throw $result;
    }

    /**
     * A flat in Odesa without conditions, except for the given ones.
     */
    public static function description(mixed ...$conditions): Description
    {
        return new Description(...$conditions + [
            'isSearch' => true, 'housing' => Housing::Flat, 'cities' => ['Одеса'],
            'priceMax' => null, 'currency' => Currency::Uah,
            'roomsMin' => null, 'roomsMax' => null, 'euroTwoRoom' => EuroTwoRoomChoice::Flag,
            'floorMin' => null, 'floorMax' => null, 'notLastFloor' => false,
            'areaMin' => null, 'areaMax' => null,
            'places' => [], 'wishes' => [], 'unclear' => [],
            'usage' => new ModelUsage('gpt-6-luna', 1000, 200),
        ]);
    }
}
