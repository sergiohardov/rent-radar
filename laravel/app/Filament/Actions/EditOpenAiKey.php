<?php

namespace App\Filament\Actions;

use App\Models\Settings;
use App\Services\Questions\OpenAiKey;
use SensitiveParameter;

class EditOpenAiKey extends EditSecret
{
    public static function getDefaultName(): string
    {
        return 'editOpenAiKey';
    }

    protected function section(): string
    {
        return 'model';
    }

    protected function savedSecret(): ?string
    {
        return app(OpenAiKey::class)->current();
    }

    protected function askOwner(#[SensitiveParameter] string $secret): ?string
    {
        return app(OpenAiKey::class)->isAccepted($secret) ? 'OpenAI' : null;
    }

    protected function saveSecret(#[SensitiveParameter] string $secret, string $owner): void
    {
        Settings::current()->fill(['openai_key' => $secret])->save();
    }

    protected function deleteSecret(): void
    {
        Settings::current()->fill(['openai_key' => null])->save();
    }
}
