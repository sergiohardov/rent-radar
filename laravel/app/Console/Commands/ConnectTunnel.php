<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Development only: the tunnel gets a new address on every start, and Telegram has to know it.
 */
class ConnectTunnel extends Command
{
    protected $signature = 'telegram:tunnel';

    protected $description = 'Tell Telegram the current address of the development tunnel';

    public function handle(): int
    {
        $host = $this->tunnelHost();

        if ($host === null) {
            $this->error('The tunnel is not ready. Start it and try again: docker compose --profile tunnel up -d');

            return self::FAILURE;
        }

        return $this->call('nutgram:hook:set', [
            'url' => "https://{$host}".route('telegram.webhook', absolute: false),
        ]);
    }

    private function tunnelHost(): ?string
    {
        try {
            return Http::timeout(3)->get('http://cloudflared:2000/quicktunnel')->json('hostname') ?: null;
        } catch (ConnectionException) {
            return null;
        }
    }
}
