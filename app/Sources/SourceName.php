<?php

namespace App\Sources;

use App\Sources\DimRia\DimRiaSource;

/**
 * A listing site we read.
 */
enum SourceName: string
{
    case DimRia = 'dimria';

    /**
     * How people know the site.
     */
    public function label(): string
    {
        return match ($this) {
            self::DimRia => 'DIM.RIA',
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
        };
    }
}
