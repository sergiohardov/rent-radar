<?php

namespace App\Enums;

use App\Contracts\ListingSource;
use App\Services\Sources\DimRia\DimRiaSource;
use App\Services\Sources\Lun\LunSource;
use App\Services\Sources\Olx\OlxSource;

/**
 * A listing site we read.
 */
enum SourceName: string
{
    case DimRia = 'dimria';
    case Lun = 'lun';
    case Olx = 'olx';

    /**
     * How people know the site.
     */
    public function label(): string
    {
        return match ($this) {
            self::DimRia => 'DIM.RIA',
            self::Lun => 'ЛУН',
            self::Olx => 'OLX',
        };
    }

    /**
     * Whether the bot keeps all the listings of a city from this site, so that a search can look
     * through them. OLX is read from the top only: it gives what is new.
     */
    public function hasCatalogue(): bool
    {
        return $this !== self::Olx;
    }

    /**
     * The hosting is abroad: without the relay the other sites refuse it every time.
     */
    public function isReachable(): bool
    {
        return $this === self::DimRia || ! app()->isProduction() || filled(config('sources.relay.url'));
    }

    /**
     * The adapter that reads this site.
     *
     * @return class-string<ListingSource>
     */
    public function adapter(): string
    {
        return match ($this) {
            self::DimRia => DimRiaSource::class,
            self::Lun => LunSource::class,
            self::Olx => OlxSource::class,
        };
    }
}
