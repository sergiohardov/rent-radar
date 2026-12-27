<?php

namespace App\Filament\Settings;

use App\Telegram\BotAccount;
use Filament\Forms\Components\TextInput;
use Illuminate\Http\Client\HttpClientException;
use SensitiveParameter;

class EditBot extends EditSecret
{
    public static function getDefaultName(): string
    {
        return 'editBot';
    }

    protected function section(): string
    {
        return 'bot';
    }

    protected function savedSecret(): ?string
    {
        return app(BotAccount::class)->token();
    }

    protected function secretInput(): TextInput
    {
        return parent::secretInput()
            // It becomes a part of an address, so nothing else may get in
            ->regex('/^\d+:[A-Za-z0-9_-]+$/')
            ->validationMessages(['regex' => $this->text('wrong')]);
    }

    protected function askOwner(#[SensitiveParameter] string $secret): ?string
    {
        return app(BotAccount::class)->findUsername($secret);
    }

    protected function saveSecret(#[SensitiveParameter] string $secret, string $owner): void
    {
        try {
            app(BotAccount::class)->switchTo($secret, $owner);
        } catch (HttpClientException) {
            $this->fail('not_connected');
        }
    }

    protected function deleteSecret(): void
    {
        app(BotAccount::class)->disconnect();
    }

    protected function afterSaving(): string
    {
        return $this->text(app(BotAccount::class)->hasPublicAddress() ? 'press_start' : 'connect_tunnel');
    }
}
