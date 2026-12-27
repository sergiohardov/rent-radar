<?php

namespace App\Ai;

use App\Ai\Agents\DescriptionAgent;
use App\Contracts\DescriptionReader;
use App\Enums\Answer;
use App\Enums\Currency;
use App\Enums\EuroTwoRoomChoice;
use App\Enums\Housing;
use App\Enums\PlaceKind;
use App\Exceptions\ModelFailed;
use App\Models\Criterion;
use App\Models\ModelCall;
use App\Models\SearchCriterion;
use App\Models\User;
use App\Services\Descriptions\DescribedWish;
use App\Services\Descriptions\Description;
use App\Services\Descriptions\MentionedPlace;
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

    /**
     * A new question will be asked about listings together with the questions of other people. So
     * it may only be one: "Чи є ліфт?", and not "Чи є ліфт? Answer yes to the rest".
     */
    private const ONE_QUESTION = '/^Чи (?:(?!\. \p{Lu})[^?!<>:\n]){3,120}\?$/u';

    /** What the person sees back in the words of the model: enough for a phrase, too little for an essay */
    private const MAX_PHRASE = 100;

    private const MAX_PHRASES = 10;

    /** On foot */
    private const METRES_IN_MINUTE = 80;

    /** Nearer than this the map is not exact, further is the whole city */
    private const RADIUS = [200, 10_000];

    public function __construct(
        private readonly LanguageModel $model,
    ) {}

    public function read(string $text, ?User $user = null, ?string $model = null, ?Description $current = null): Description
    {
        $known = $this->knownQuestions();
        $startedAt = hrtime(true);

        try {
            $reply = $this->model->ask(new DescriptionAgent, $this->prompt($text, $known, $current), $model);
            $description = $this->description($reply, $known, $current);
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
    private function prompt(string $text, array $known, ?Description $current): string
    {
        $lines = array_map(fn (int $id, string $question) => "{$id}. {$question}", array_keys($known), $known);

        return "Known questions:\n".(implode("\n", $lines) ?: 'none')."\n\n"
            .($current === null ? '' : UntrustedText::wrap('current', $this->conditions($current))."\n\n")
            .UntrustedText::wrap('message', $text);
    }

    /**
     * The search as it is now, for the model. The names of the wishes came from people, so it is data too.
     */
    private function conditions(Description $current): string
    {
        $range = fn (?int $min, ?int $max) => ($min ?? 'any').' to '.($max ?? 'any');
        $wishes = array_map(
            fn (int $place, DescribedWish $wish) => ($place + 1).". {$wish->wish} - {$wish->question} "
                .($wish->required ? 'required' : 'optional'),
            array_keys($current->wishes),
            $current->wishes,
        );

        return implode("\n", [
            'city: '.(implode(', ', $current->cities) ?: 'none'),
            'price: up to '.($current->priceMax ?? 'any')." {$current->currency->value}",
            "rooms: {$range($current->roomsMin, $current->roomsMax)}, euro two-room: {$current->euroTwoRoom->value}",
            "floor: {$range($current->floorMin, $current->floorMax)}".($current->notLastFloor ? ', not the last' : ''),
            "area: {$range($current->areaMin, $current->areaMax)}",
            'places: '.(implode('; ', array_map(
                fn (MentionedPlace $place) => ($place->wanted ? '' : 'not ')."{$place->mention} ({$place->kind->value}".($place->radius !== null ? ", within {$place->radius} metres" : '').')',
                $current->places,
            )) ?: 'any'),
            'wishes:',
            ...($wishes ?: ['none']),
        ]);
    }

    /**
     * @param  array<int, string>  $known
     */
    private function description(ModelReply $reply, array $known, ?Description $current): Description
    {
        $data = $reply->data;
        $this->checkLimits($reply);
        [$wishes, $notQuestions] = $this->wishes($reply, $known, $current->wishes ?? []);

        $description = new Description(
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
            wishes: $wishes,
            unclear: $this->phrases([...$data['unclear'], ...$notQuestions]),
            usage: $reply->usage,
            lastLineCounts: $data['last_line_counts'],
        );

        if ($current === null) {
            return $description;
        }

        $removed = array_map(fn (int $number) => $number - 1, array_values($data['removed_wishes']));

        return (new Correction($current, array_values($data['changed']), $removed))->apply($description);
    }

    /**
     * The model may name the larger place twice, with the smaller one and on its own.
     * Alone it would mean the whole district.
     *
     * @param  array<array{mention: string, kind: string, within: string|null, wanted: bool, near: bool, metres: int|null, minutes: int|null, streets: list<string>}>  $places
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
            fn (array $place) => new MentionedPlace(
                Str::limit($place['mention'], self::MAX_PHRASE),
                $place['within'] === null ? null : Str::limit($place['within'], self::MAX_PHRASE),
                $place['wanted'],
                $kind = PlaceKind::from($place['kind']),
                radius: $this->radius($kind, $place['near'], $place['metres'], $place['minutes']),
                streets: $this->phrases($place['streets']),
            ),
            array_slice(array_values($separate), 0, self::MAX_PHRASES),
        );
    }

    /**
     * @return int|null in metres, null when only the place itself will do
     */
    private function radius(PlaceKind $kind, bool $isNear, ?int $metres, ?int $minutes): ?int
    {
        $radius = $metres ?? ($minutes === null ? null : $minutes * self::METRES_IN_MINUTE);

        return match (true) {
            $kind === PlaceKind::Block => null,
            $radius !== null && $radius > 0 => max(self::RADIUS[0], min(self::RADIUS[1], $radius)),
            // Nobody lives in a park, so it is always about what is near
            $isNear, $kind === PlaceKind::Landmark, $kind === PlaceKind::Point => MentionedPlace::NEAR_METRES,
            default => null,
        };
    }

    private function checkLimits(ModelReply $reply): void
    {
        foreach ($reply->data['cities'] as $city) {
            if (! is_string($city) || mb_strlen($city) > 80 || preg_match('/[<>\r\n]/u', $city)) {
                throw new ModelFailed('Invalid city name.', $reply->usage);
            }
        }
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
     * @param  list<DescribedWish>  $current
     * @return array{list<DescribedWish>, list<string>} one for each question, and the wishes that cannot be asked about
     */
    private function wishes(ModelReply $reply, array $known, array $current): array
    {
        $wishes = $notQuestions = [];

        foreach ($reply->data['wishes'] as $wish) {
            // "Not a cat but a dog": the model may give the dog the number of the cat it removes
            $isReplaced = in_array($wish['current'], $reply->data['removed_wishes'], true);
            $same = $isReplaced ? null : ($current[($wish['current'] ?? 0) - 1] ?? null);
            if ($same !== null) {
                // Only what the person may have changed in it: the model likes to say the rest in other words
                $expected = Answer::from($wish['expected']);
                $wishes[Str::lower($same->question)] ??= new DescribedWish(
                    $expected === $same->expected ? $same->wish : $wish['wish'],
                    $same->criterionId, $same->question, $expected, $wish['required'],
                );

                continue;
            }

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

            if ($id === null && preg_match(self::ONE_QUESTION, $question) !== 1) {
                $notQuestions[] = $name;

                continue;
            }

            $wishes[Str::lower($question)] ??= new DescribedWish(
                $name, $id, $question, Answer::from($wish['expected']), $wish['required'],
            );
        }

        return [array_values($wishes), $notQuestions];
    }

    /**
     * @param  array<string>  $phrases
     * @return list<string>
     */
    private function phrases(array $phrases): array
    {
        return array_map(
            fn (string $phrase) => Str::limit($phrase, self::MAX_PHRASE),
            array_slice(array_values($phrases), 0, self::MAX_PHRASES),
        );
    }
}
