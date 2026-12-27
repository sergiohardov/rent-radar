<?php

namespace App\Console\Commands;

use App\Contracts\DescriptionReader;
use App\Exceptions\ModelFailed;
use App\Services\Descriptions\DescribedWish;
use App\Services\Descriptions\Description;
use App\Services\Descriptions\MentionedPlace;
use Illuminate\Console\Command;

/**
 * Asks a real model and only prints: no search is created. Costs a fraction of a cent.
 */
class ReadDescription extends Command
{
    protected $signature = 'descriptions:read
        {text : what a person would write to the bot, in quotes}
        {--model= : a model from config/ai.php, the default one if omitted}';

    protected $description = 'Show how a language model understands the description of a search';

    public function handle(DescriptionReader $reader): int
    {
        $model = $this->option('model') ?? config('ai.model');
        if (! array_key_exists($model, config('ai.models'))) {
            $this->error("No model {$model} in config/ai.php, there are: ".implode(', ', array_keys(config('ai.models'))));

            return self::FAILURE;
        }

        $startedAt = microtime(true);

        try {
            $description = $reader->read($this->argument('text'), model: $model);
        } catch (ModelFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Condition', 'Value'], $this->conditions($description));
        if ($description->wishes !== []) {
            $this->table(['Wish', 'Question', 'Wanted', 'Required', 'Known'], array_map(fn (DescribedWish $wish) => [
                $wish->wish, $wish->question, $wish->expected->value, $wish->required ? 'yes' : 'no', $wish->criterionId ?? 'new',
            ], $description->wishes));
        }

        $usage = $description->usage;
        assert($usage !== null);
        $this->line(sprintf(
            '%s: %d tokens in, %d out, $%.5f, %.1f s',
            $usage->model, $usage->inputTokens, $usage->outputTokens, $usage->costUsd(), microtime(true) - $startedAt,
        ));

        return self::SUCCESS;
    }

    /**
     * @return list<array{string, string}>
     */
    private function conditions(Description $description): array
    {
        return [
            ['is a search', $description->isSearch ? 'yes' : 'no'],
            ['housing', $description->housing->value],
            ['cities', implode(', ', $description->cities) ?: '-'],
            ['price', $this->range(null, $description->priceMax).' '.$description->currency->value],
            ['rooms', $this->range($description->roomsMin, $description->roomsMax)],
            ['euro two-room', $description->euroTwoRoom->value],
            ['floor', $this->range($description->floorMin, $description->floorMax).($description->notLastFloor ? ', not the last' : '')],
            ['area', $this->range($description->areaMin, $description->areaMax)],
            ['places', implode('; ', array_map($this->place(...), $description->places)) ?: '-'],
            ['unclear', implode('; ', $description->unclear) ?: '-'],
        ];
    }

    private function range(?int $min, ?int $max): string
    {
        return $min === null && $max === null ? 'any' : "{$min}..{$max}";
    }

    private function place(MentionedPlace $place): string
    {
        return ($place->wanted ? '' : 'not ').$place->mention.($place->within !== null ? " ({$place->within})" : '');
    }
}
