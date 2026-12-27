<?php

namespace App\Ai;

use App\Exceptions\ModelFailed;
use App\Services\Questions\OpenAiKey;
use Illuminate\Http\Client\RequestException;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Responses\StructuredAgentResponse;

/**
 * Calls Claude or OpenAI through laravel/ai: the model decides which of them.
 */
final class LanguageModel
{
    public function __construct(
        private readonly OpenAiKey $openAiKey,
    ) {}

    /**
     * @param  Agent&HasStructuredOutput  $agent  what the model is told and the shape of its answer
     * @param  string|null  $model  a key of "models" in config/ai.php, null for the default one
     *
     * @throws ModelFailed
     */
    public function ask(Agent&HasStructuredOutput $agent, string $prompt, ?string $model = null): ModelReply
    {
        $model ??= config('ai.model');
        // Not config("ai.models.{$model}"): a name may have a dot in it
        $provider = config('ai.models')[$model]['provider']
            ?? throw new InvalidArgumentException("The model {$model} is not in config/ai.php.");

        // The package reads the key from the config when it first needs the provider
        config(['ai.providers.openai.key' => $this->openAiKey->current()]);

        try {
            $response = $agent->prompt($prompt, provider: $provider, model: $model);
        } catch (AiException|RequestException $e) {
            throw new ModelFailed("{$model}: {$e->getMessage()}", previous: $e);
        }

        $usage = new ModelUsage($model, $response->usage->inputTokens, $response->usage->outputTokens);

        // A refusal and an answer cut in the middle do not throw, they come back empty
        $data = $response instanceof StructuredAgentResponse ? $response->structured : [];
        if ($data === []) {
            throw new ModelFailed("{$model} gave no answer.", $usage);
        }

        return new ModelReply($data, $usage);
    }
}
