<?php

namespace App\Console\Commands;

use App\Contracts\DescriptionReader;
use App\Exceptions\ModelFailed;
use App\Models\SearchDraft;
use App\Services\Descriptions\DescribedWish;
use App\Services\Descriptions\Description;
use App\Services\Descriptions\MentionedPlace;
use BackedEnum;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Asks a real model to read what people write to the bot and compares it with what they meant: the
 * phrases it was wrong about, small talk and attempts to give it orders. For development, like
 * models:compare. After a change in DescriptionAgent run it a few times: the answers differ. Costs a few cents.
 */
class CheckDescriptions extends Command
{
    protected $signature = 'descriptions:check
        {--model= : a model from config/ai.php, the default one if omitted}
        {--only= : ids that begin with this, e.g. inject}
        {--part=1/1 : 2/4 is the second quarter of the cases, to run the quarters at the same time}';

    protected $description = 'Check how a language model reads descriptions of searches (calls the real API)';

    private const CASES = 'tests/Fixtures/model-eval/descriptions.json';

    public function handle(DescriptionReader $reader): int
    {
        /** @var list<array{id: string, say: list<string>, expect: array<string, mixed>}> $cases */
        $cases = json_decode((string) file_get_contents(base_path(self::CASES)), true);
        [$part, $parts] = array_map(intval(...), explode('/', (string) $this->option('part')));
        $right = $checked = 0;
        $usd = 0.0;

        foreach ($cases as $number => $case) {
            if ($number % $parts !== $part - 1 || ! str_starts_with($case['id'], (string) $this->option('only'))) {
                continue;
            }

            $checked++;
            try {
                [$description, $cost] = $this->read($reader, $case['say']);
            } catch (ModelFailed $e) {
                $this->error("{$case['id']}: {$e->getMessage()}");

                continue;
            }
            $usd += $cost;

            $mistakes = $this->mistakes($description, $case['expect']);
            $right += (int) ($mistakes === []);
            foreach ($mistakes as $mistake) {
                $this->line("{$case['id']}: {$mistake}");
            }
        }

        $this->info(sprintf('%d of %d are right, $%.4f', $right, $checked, $usd));

        return $right === $checked ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The first message, then corrections one after another, as in the bot.
     *
     * @param  list<string>  $messages
     * @return array{Description, float}
     */
    private function read(DescriptionReader $reader, array $messages): array
    {
        $draft = new SearchDraft(['city_id' => 1]);
        $usd = 0.0;

        foreach ($messages as $message) {
            $text = $draft->textWith($message);
            $description = $reader->read($text, model: $this->option('model'), current: $draft->description);
            $usd += $description->usage?->costUsd() ?? 0;
            // No directory here: the names are what is checked
            $draft->fill(['text' => $text, 'description' => $description->withPlaces(array_map(
                fn (MentionedPlace $place) => $place->settled(null), $description->places,
            ))]);
        }
        assert(isset($description));

        return [$description, $usd];
    }

    /**
     * @param  array<string, mixed>  $expected
     * @return list<string>
     */
    private function mistakes(Description $description, array $expected): array
    {
        $mistakes = [];
        foreach ($expected as $what => $value) {
            $actual = match ($what) {
                'places' => array_map($this->place(...), $description->places),
                'blockStreets' => array_merge(...array_map(fn (MentionedPlace $place) => $place->streets, $description->places)),
                'wishes' => array_map(
                    fn (DescribedWish $wish) => "{$wish->question} {$wish->expected->value} ".($wish->required ? 'required' : 'optional'),
                    $description->wishes,
                ),
                'noQuestionLike' => implode(' ', array_column($description->wishes, 'question')),
                default => $description->{$what} instanceof BackedEnum ? $description->{$what}->value : $description->{$what},
            };

            $isRight = match (true) {
                $what === 'noQuestionLike' => ! Str::contains($actual, $value, ignoreCase: true),
                is_array($value) => $this->areSame(array_values($value), $actual),
                default => $actual === $value,
            };
            if (! $isRight) {
                $mistakes[] = "{$what} is ".json_encode($actual, JSON_UNESCAPED_UNICODE).', expected '.json_encode($value, JSON_UNESCAPED_UNICODE);
            }
        }

        return $mistakes;
    }

    /**
     * "not street Генуезька", "landmark парк Перемоги 800": the last is the distance in metres.
     */
    private function place(MentionedPlace $place): string
    {
        return implode(' ', array_filter([$place->wanted ? null : 'not', $place->kind->value, $place->mention, $place->radius]));
    }

    /**
     * In any order. The model may keep a name in either language, so the ends of the words may differ.
     *
     * @param  list<string>  $expected  "*" is for any kind of a place
     * @param  list<string>  $actual
     */
    private function areSame(array $expected, array $actual): bool
    {
        $simple = fn (string $text) => (string) preg_replace('/(?<=\p{L}{4})(ая|а|я|ія|ия)\b/u', '', mb_strtolower($text));
        $matches = fn (string $one, string $other) => Str::is($simple($one), $simple($other));

        return count($expected) === count($actual)
            && array_all($expected, fn (string $one) => array_any($actual, fn (string $other) => $matches($one, $other)));
    }
}
