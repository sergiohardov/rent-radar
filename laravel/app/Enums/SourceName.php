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
