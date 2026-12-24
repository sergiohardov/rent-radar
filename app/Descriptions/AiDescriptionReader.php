<?php

namespace App\Descriptions;

use App\Ai\LanguageModel;
use App\Ai\ModelFailed;
use App\Ai\ModelReply;
use App\Ai\ModelUsage;
use App\Matching\EuroTwoRoomChoice;
use App\Models\Criterion;
use App\Models\ModelCall;
use App\Models\SearchCriterion;
use App\Models\User;
use App\Money\Currency;
use App\Questions\Answer;
use Illuminate\Support\Str;

/**
 * The schema guarantees the shape of the answer, not its sense: the limits and the
 * numbers of the questions are checked here. Every call is written down with its cost.
 */
final class AiDescriptionReader implements DescriptionReader
{
    /** Questions of other people the model may choose from, the most used ones */
    private const KNOWN_QUESTIONS = 20;

    /** Outside of these it is a mistake of the model, not a flat */
    private const LIMITS = [
        'price' => [1, 10_000_000],
        'rooms' => [1, 20],
        'floor' => [0, 100],
        'area' => [1, 1_000],
    ];

    /** As the columns for a wish and a question hold */
    private const MAX_LENGTH = 255;

    public function __construct(
        private readonly LanguageModel $model,
    ) {}

    public function read(string $text, ?User $user = null, ?string $model = null): Description
    {
        $known = $this->knownQuestions();
        $startedAt = hrtime(true);

        try {
            $reply = $this->model->ask(new DescriptionAgent, $this->prompt($text, $known), $model);
            $description = $this->description($reply, $known);
        } catch (ModelFailed $e) {
            ModelCall::record($e->paid ?? new ModelUsage($model ?? config('ai.model'), 0, 0), $startedAt, failed: true, user: $user);

            throw $e;
        }

        ModelCall::record($reply->usage, $startedAt, failed: false, user: $user);

        return $description;
    }

    /**
     * @return array<int, string> by the id of the criterion
     */
    private function knownQuestions(): array
    {
        return Criterion::query()
            ->orderByDesc(SearchCriterion::selectRaw('count(*)')->whereColumn('criterion_id', 'criteria.id'))
            ->orderBy('id')
            ->limit(self::KNOWN_QUESTIONS)
            ->pluck('question', 'id')
            ->all();
    }

    /**
     * @param  array<int, string>  $known
     */
    private function prompt(string $text, array $known): string
    {
        $lines = array_map(fn (int $id, string $question) => "{$id}. {$question}", array_keys($known), $known);

        return "Known questions:\n".(implode("\n", $lines) ?: 'none')."\n\n<message>\n{$text}\n</message>";
    }

    /**
     * @param  array<int, string>  $known
     */
    private function description(ModelReply $reply, array $known): Description
    {
        $data = $reply->data;
        $this->checkLimits($reply);

        return new Description(
            isSearch: $data['is_search'],
            housing: Housing::from($data['housing']),
            cities: array_values(array_unique($data['cities'])),
            priceMax: $data['price_max'],
            currency: Currency::from($data['currency']),
            roomsMin: $data['rooms_min'],
            roomsMax: $data['rooms_max'],
            euroTwoRoom: EuroTwoRoomChoice::from($data['euro_two_room']),
            floorMin: $data['floor_min'],
            floorMax: $data['floor_max'],
            notLastFloor: $data['not_last_floor'],
            areaMin: $data['area_min'],
            areaMax: $data['area_max'],
            places: $this->places($data['places']),
            wishes: $this->wishes($reply, $known),
            unclear: array_values($data['unclear']),
            usage: $reply->usage,
            lastLineCounts: $data['last_line_counts'],
        );
    }

    /**
     * The model may name the larger place twice, with the smaller one and on its own.
     * Alone it would mean the whole district.
     *
     * @param  array<array{mention: string, within: string|null, wanted: bool}>  $places
     * @return list<MentionedPlace>
     */
    private function places(array $places): array
    {
        $larger = array_map(
            fn (array $place) => [Str::lower($place['within'] ?? ''), $place['wanted']],
            $places,
        );
        $separate = array_filter(
            $places,
            fn (array $place) => ! in_array([Str::lower($place['mention']), $place['wanted']], $larger, true),
        );

        return array_map(
            fn (array $place) => new MentionedPlace($place['mention'], $place['within'], $place['wanted']),
            array_values($separate),
        );
    }

    private function checkLimits(ModelReply $reply): void
    {
        foreach (self::LIMITS as $name => [$lowest, $highest]) {
            $min = $reply->data["{$name}_min"] ?? null;
            $max = $reply->data["{$name}_max"] ?? null;

            foreach (array_filter([$min, $max], is_int(...)) as $value) {
                if ($value < $lowest || $value > $highest) {
                    throw new ModelFailed("{$reply->usage->model} gave {$name} {$value}.", $reply->usage);
                }
            }
            if ($min !== null && $max !== null && $min > $max) {
                throw new ModelFailed("{$reply->usage->model} gave {$name} from {$min} to {$max}.", $reply->usage);
            }
        }
    }

    /**
     * @param  array<int, string>  $known
     * @return list<DescribedWish> one for each question
     */
    private function wishes(ModelReply $reply, array $known): array
    {
        $wishes = [];

        foreach ($reply->data['wishes'] as $wish) {
            // A made up number: the question itself is still good. And a known one may come without its number
            $id = isset($known[$wish['criterion_id']])
                ? $wish['criterion_id']
                : (array_search($wish['question'], $known, true) ?: null);
            $question = $known[$id] ?? $wish['question'];
            // "Бажано з балконом": that it is optional is in "required" already, and the model repeats it whatever it is told
            $name = Str::ucfirst((string) preg_replace('/^бажано\s+/iu', '', $wish['wish']));

            if (max(mb_strlen($name), mb_strlen($question)) > self::MAX_LENGTH) {
                throw new ModelFailed("{$reply->usage->model} gave a too long wish.", $reply->usage);
            }

            $wishes[Str::lower($question)] ??= new DescribedWish(
                $name, $id, $question, Answer::from($wish['expected']), $wish['required'],
            );
        }

        return array_values($wishes);
    }
}
