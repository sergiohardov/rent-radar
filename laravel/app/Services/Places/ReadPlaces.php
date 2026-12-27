<?php

namespace App\Services\Places;

use App\Ai\Agents\PlacesAgent;
use App\Ai\LanguageModel;
use App\Ai\ModelUsage;
use App\Ai\Quote;
use App\Ai\UntrustedText;
use App\Exceptions\ModelFailed;
use App\Models\Listing;
use App\Models\ModelCall;

/**
 * Asks a model where the flat is by the words of its owner: OLX names only a large district,
 * and the street and the complex are in the text. The model writes the names out, and the code
 * compares them with the search.
 */
final class ReadPlaces
{
    /** Right before a name they mean that the flat is not there, whatever the model says */
    private const NEAR = '(?:біля|поблизу|поруч(?: з| із| зі)?|недалеко від|неподалік(?: від)?|хвилин(?:и|ах)? до|возле|около|вблизи|рядом(?: с| со)?|недалеко от|минут(?:ы|ах)? до|мин до|хв до|вид на|вигляд на)';

    public function __construct(
        private readonly LanguageModel $model,
    ) {}

    /**
     * @param  list<int>  $forUsers  ids of those whose searches ask for the place
     * @return list<array{kind: string, name: string}> only where the flat is, not what is near
     *
     * @throws ModelFailed
     */
    public function read(Listing $listing, array $forUsers = []): array
    {
        $text = trim("{$listing->title}\n\n{$listing->description}");
        $startedAt = hrtime(true);

        try {
            $reply = $this->model->ask(new PlacesAgent, UntrustedText::wrap('listing', $text));
        } catch (ModelFailed $e) {
            ModelCall::record($e->paid ?? new ModelUsage(config('ai.model'), 0, 0), $startedAt, failed: true, listing: $listing, forUsers: $forUsers);

            throw $e;
        }

        ModelCall::record($reply->usage, $startedAt, failed: false, listing: $listing, forUsers: $forUsers);

        $places = [];
        foreach ($reply->data['places'] ?? [] as $place) {
            if ($place['relation'] === 'in' && $this->isProven($place['quote'], $place['name'], $text)) {
                $places["{$place['kind']} ".mb_strtolower($place['name'])] = ['kind' => $place['kind'], 'name' => $place['name']];
            }
        }

        return array_values($places);
    }

    private function isProven(string $quote, string $name, string $text): bool
    {
        return Quote::isIn($quote, $text)
            && $this->isSameName($quote, $name)
            && preg_match('/\b'.self::NEAR.'\W+'.preg_quote($quote, '/').'/iu', $text) !== 1
            && preg_match('/^\W*'.self::NEAR.'\b/iu', $quote) !== 1;
    }

    /**
     * The name is the quote in another case: the words begin alike, and the numbers are the same.
     * A model may take "53 жемчужине" for the 54th.
     */
    private function isSameName(string $quote, string $name): bool
    {
        $quoted = PlaceName::of($quote)->words;
        $named = PlaceName::of($name)->words;

        return $named !== [] && array_all($named, fn (string $word) => array_any(
            $quoted,
            fn (string $other) => ctype_digit($word) ? $word === $other : substr($word, 0, 3) === substr($other, 0, 3),
        ));
    }
}
