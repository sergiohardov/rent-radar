<?php

namespace App\Telegram;

use App\Listings\RentalTerm;
use App\Matching\Condition;
use App\Models\Decision;
use App\Models\Listing;
use App\Money\Currency;
use App\Money\ExchangeRates;

/**
 * The text of a card, Telegram HTML: what decides at a glance goes first,
 * then what is unknown, then a warning about the term.
 */
final class ListingCard
{
    private const SIGNS = [
        'UAH' => 'грн',
        'USD' => '$',
        'EUR' => '€',
    ];

    public function __construct(
        private readonly ExchangeRates $rates,
        private readonly RentalTerm $term,
    ) {}

    public function text(Decision $decision): string
    {
        $listing = $decision->listing;

        $main = array_filter([
            '💵 '.$this->price($listing),
            $this->line('🏠', $this->flat($decision)),
            $this->line('📍', e($listing->address)),
        ]);
        $unknown = $decision->unknown
            // A missing price is already in the first line
            ->reject(fn (Condition $condition) => $condition === Condition::Price && $listing->price === null)
            ->map(fn (Condition $condition) => '❓ '.__("card.unknown.{$condition->value}"));

        $term = $this->term->quote($listing->title, $listing->description);

        return collect([
            implode("\n", $main),
            $unknown->implode("\n"),
            $term !== null ? '⚠️ '.__('card.term', ['quote' => e($term)]) : null,
            $listing->source->label(),
        ])
            ->filter()
            ->implode("\n\n");
    }

    /**
     * "10 000 грн", "350 $ (≈ 15 800 грн)"
     */
    private function price(Listing $listing): string
    {
        if ($listing->price === null) {
            return '<b>'.__('card.price_unknown').'</b>';
        }

        $price = '<b>'.trim($this->money($listing->price).' '.(self::SIGNS[$listing->currency?->value] ?? '')).'</b>';
        $rate = $listing->currency !== null ? $this->rates->uahPer($listing->currency) : null;
        if ($listing->currency === Currency::Uah || $rate === null) {
            return $price;
        }

        return "{$price} (≈ {$this->money((int) round($listing->price * $rate, -2))} ".self::SIGNS['UAH'].')';
    }

    /**
     * "2 кімнати · 52 м² · 7 поверх з 16", without what the site does not say.
     */
    private function flat(Decision $decision): string
    {
        $listing = $decision->listing;

        /** @var list<string|null> $parts */
        $parts = [
            match (true) {
                $decision->euro_two_room => __('card.euro_two_room'),
                $listing->rooms !== null => trans_choice('card.rooms', $listing->rooms),
                default => null,
            },
            $listing->area !== null ? "{$listing->area} м²" : null,
            match (true) {
                $listing->floor === null => null,
                $listing->floors_total === null => __('card.floor', ['floor' => $listing->floor]),
                default => __('card.floor_of', ['floor' => $listing->floor, 'total' => $listing->floors_total]),
            },
        ];

        return implode(' · ', array_filter($parts));
    }

    private function line(string $icon, string $text): ?string
    {
        return $text !== '' ? "{$icon} {$text}" : null;
    }

    private function money(int $amount): string
    {
        return number_format($amount, thousands_separator: ' ');
    }
}
