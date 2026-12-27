<?php

namespace App\Services\Sources;

use App\Exceptions\UnexpectedResponse;
use App\Services\Sources\DimRia\DimRiaSource;
use App\Services\Sources\Lun\LunSource;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Read a list and a card once per configuration. Never publish a response body or an exception. */
final class SourceCheck
{
    public static function key(): string
    {
        return 'sources:availability:v2:'.(filled(config('sources.relay.url')) ? 'relay' : 'direct');
    }

    public function __invoke(DimRiaSource $dimria, LunSource $lun): void
    {
        if (Cache::has(self::key())) {
            return;
        }

        $result = ['checked_at' => now()->toIso8601String()];
        foreach (['dimria' => $dimria, 'lun' => $lun] as $name => $site) {
            $stage = '';
            $result[$name] = false;
            try {
                $params = $name === 'dimria' ? ['state_id' => 12, 'city_id' => 12] : ['geo_id' => 10016589];
                $list = $site->fetch($params);
                if (! $list->valid() || ! ctype_digit($list->current()->externalId)) {
                    $result['errors'][$name] = 'empty';

                    continue;
                }

                $stage = 'card_';
                $first = $list->current();
                $listing = $first->read();
                if ($site instanceof LunSource && $listing !== null) {
                    $listing = $site->check($first->externalId, 8);
                }
                if ($listing?->externalId === $first->externalId) {
                    $result[$name] = true;
                } else {
                    $result['errors'][$name] = 'card_unavailable';
                }
            } catch (Throwable $error) {
                $result['errors'][$name] = $stage.match (true) {
                    $error instanceof RequestException => 'http_'.$error->response->status(),
                    $error instanceof ConnectionException => 'connection',
                    $error instanceof UnexpectedResponse => 'format',
                    default => 'error',
                };
            }
        }

        Cache::forever(self::key(), $result);
    }
}
