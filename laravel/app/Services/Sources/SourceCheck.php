<?php

namespace App\Services\Sources;

use App\Services\Sources\DimRia\DimRiaSource;
use App\Services\Sources\Lun\LunSource;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** One read per site on a new installation. No listings or error messages are published. */
final class SourceCheck
{
    public const KEY = 'sources:availability:v1';

    public function __invoke(DimRiaSource $dimria, LunSource $lun): void
    {
        if (Cache::has(self::KEY)) {
            return;
        }

        $result = ['checked_at' => now()->toIso8601String()];
        foreach (['dimria' => $dimria, 'lun' => $lun] as $name => $site) {
            try {
                $params = $name === 'dimria' ? ['state_id' => 12, 'city_id' => 12] : ['geo_id' => 10016589];
                $result[$name] = false;
                foreach ($site->fetch($params) as $first) {
                    $result[$name] = $first->read() !== null;
                    break;
                }
            } catch (Throwable) {
                $result[$name] = false;
            }
        }

        Cache::forever(self::KEY, $result);
    }
}
