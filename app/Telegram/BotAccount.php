<?php

namespace App\Telegram;

use App\Models\Settings;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * Which bot the app speaks for, an admin sets it in the panel.
 *
 * The token is a part of the address of every request, so the exceptions from here
 * may have it in their text: do not log them.
 */
final class BotAccount
{
    public function token(): ?string
    {
        return Settings::current()->bot_token;
    }

    /** Without @ */
    public function username(): ?string
    {
        return Settings::current()->bot_username;
    }

    /**
     * @return string|null null when Telegram does not know the token
     *
     * @throws HttpClientException when Telegram does not answer
     */
    public function findUsername(#[SensitiveParameter] string $token): ?string
    {
        $response = $this->call($token, 'getMe');

        return in_array($response->status(), [401, 404], true) ? null : $response->throw()->json('result.username');
    }

    /**
     * Messages to the new bot start to come here, messages to the old one stop.
     *
     * @throws HttpClientException when Telegram did not connect the new bot, then the old one stays
     */
    public function switchTo(#[SensitiveParameter] string $token, string $username): void
    {
        $oldToken = $this->token();

        if ($this->hasPublicAddress()) {
            $this->call($token, 'setWebhook', [
                // Not from the address of the request: the panel may be open by http
                'url' => rtrim(config('app.url'), '/').route('telegram.webhook', absolute: false),
                // The same as Nutgram expects in safe mode
                'secret_token' => md5(config('app.key')),
            ])->throw();
        }

        Settings::current()->fill(['bot_token' => $token, 'bot_username' => $username])->save();

        if (filled($oldToken) && $this->botId($oldToken) !== $this->botId($token)) {
            $this->stopMessages($oldToken);
        }
    }

    /**
     * The app stays without a bot: nobody gets answers or cards until an admin sets another one.
     */
    public function disconnect(): void
    {
        $token = $this->token();
        Settings::current()->fill(['bot_token' => null, 'bot_username' => null])->save();

        if (filled($token)) {
            $this->stopMessages($token);
        }
    }

    /**
     * Telegram sends messages only to https. In development the tunnel gives such an address, see telegram:tunnel.
     */
    public function hasPublicAddress(): bool
    {
        return str_starts_with(config('app.url'), 'https://');
    }

    /**
     * The bot may be deleted in Telegram already, that is no reason to fail.
     */
    private function stopMessages(#[SensitiveParameter] string $token): void
    {
        rescue(fn () => $this->call($token, 'deleteWebhook'), report: false);
    }

    /**
     * @param  array<string, string>  $parameters
     */
    private function call(#[SensitiveParameter] string $token, string $method, array $parameters = []): Response
    {
        return Http::timeout(5)->post("https://api.telegram.org/bot{$token}/{$method}", $parameters);
    }

    /**
     * "123456:AAE…" → "123456". BotFather may give the same bot a new token.
     */
    private function botId(#[SensitiveParameter] string $token): string
    {
        return strstr($token, ':', before_needle: true) ?: $token;
    }
}
