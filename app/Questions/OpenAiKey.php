<?php

namespace App\Questions;

use App\Models\Settings;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * The key for the calls to OpenAI: the one from the admin panel, or else from .env.
 */
final class OpenAiKey
{
    public function current(): ?string
    {
        return Settings::current()->openai_key ?? config('ai.providers.openai.key');
    }

    /**
     * Asks OpenAI for the list of models, which is free.
     *
     * @throws HttpClientException when OpenAI does not answer, so nothing is known about the key
     */
    public function isAccepted(#[SensitiveParameter] string $key): bool
    {
        $response = Http::withToken($key)->timeout(10)->get(config('ai.providers.openai.url').'/models');

        // A key with limited rights may not see the list (403), but it is a real one
        return match ($response->status()) {
            401 => false,
            403 => true,
            default => $response->throw()->successful(),
        };
    }
}
