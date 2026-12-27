<?php

namespace App\Telegram;

use App\Contracts\ExchangeRates;
use App\Enums\Answer;
use App\Enums\Condition;
use App\Enums\Currency;
use App\Enums\PlaceKind;
use App\Models\Decision;
use App\Models\Listing;
use App\Models\SearchCriterion;
use App\Services\Listings\RentalTerm;
use Illuminate\Support\Str;

/**
 * The text of a card, Telegram HTML: what decides at a glance goes first, then
 * the wishes of the person, then what is unknown and a warning about the term.
 */
final class ListingCard
{
    /** Telegram allows 1024 under a photo and counts an emoji as two */
    private const MAX_LENGTH = 1000;

    private const MAX_QUOTE_LENGTH = 120;

    /** From the text, besides the address */
    private const MAX_PLACES = 3;

    public function __construct(
        private readonly ExchangeRates $rates,
        private readonly RentalTerm $term,
    ) {}

    public function text(Decision $decision): string
    {
        // Many wishes with long quotes may not fit: the last quotes go first, the answers stay
        $quotes = $decision->search->wishes->count();
        do {
            $text = $this->compose($decision, $quotes);
        } while ($quotes-- > 0 && mb_strlen(html_entity_decode(strip_tags($text))) > self::MAX_LENGTH);

        return $text;
    }

    private function compose(Decision $decision, int $quotes): string
    {
        $listing = $decision->listing;

        $main = array_filter([
            '💵 '.$this->price($listing),
            $this->line('🏠', $this->flat($decision)),
            $this->line('📍', e($this->place($listing))),
        ]);
        $unknown = $decision->unknown
            // A missing price is already in the first line
            ->reject(fn (Condition $condition) => $condition === Condition::Price && $listing->price === null)
            ->map(fn (Condition $condition) => '❓ '.__("card.unknown.{$condition->value}"));

        $term = $this->term->quote($listing->title, $listing->description);

        return collect([
            implode("\n", $main),
            $listing->published_at?->lt(now()->subDays(30)) ? __('card.old') : null,
            $this->wishes($decision, $quotes),
            $unknown->implode("\n"),
            $term !== null ? '⚠️ '.__('card.term', ['quote' => e($term)]) : null,
            $listing->is_owner === true ? __('card.owner', ['site' => e($listing->siteName())]) : e($listing->siteName()),
        ])
            ->filter()
            ->implode("\n\n");
    }

    /**
     * "Канатная · Приморський район": OLX gives only the district, the rest is from the text.
     */
    private function place(Listing $listing): string
    {
        $address = (string) $listing->address;
        $named = array_filter(
            [...$listing->namedInText(PlaceKind::Complex), ...$listing->namedInText(PlaceKind::Street), ...$listing->namedInText(PlaceKind::District)],
            fn (string $name) => mb_stripos($address, $name) === false,
        );

        return implode(' · ', array_filter([...array_slice($named, 0, self::MAX_PLACES), $address]));
    }

    /**
     * "✅ Можна з котом: «за домовленістю»", a line for every wish.
     *
     * @param  int  $quotes  how many of the wishes keep their quote
     */
    private function wishes(Decision $decision, int $quotes): string
    {
        $answers = $decision->listing->answers->keyBy('criterion_id');

        return $decision->search->wishes->values()->map(function (SearchCriterion $wish, int $i) use ($answers, $quotes) {
            $found = $answers->get($wish->criterion_id);
            $answer = $found?->answer;

            $sign = match ($answer) {
                null, Answer::Unknown => '❓',
                Answer::Conditional => '⚠️',
                $wish->expected => '✅',
                default => '➖',
            };
            $text = match ($answer) {
                null => __('card.wish.unchecked', ['wish' => $wish->wish]),
                Answer::Unknown => __('card.wish.unknown', ['wish' => $wish->wish]),
                default => $i < $quotes
                    ? __('card.wish.quote', ['wish' => $wish->wish, 'quote' => $this->shorten((string) $found->quote)])
                    : $wish->wish,
            };

            return "{$sign} ".e($text);
        })->implode("\n");
    }

    private function shorten(string $quote): string
    {
        return Str::limit(rtrim(Str::squish($quote), '.,;: '), self::MAX_QUOTE_LENGTH, '…', preserveWords: true);
    }

    /**
     * "10 000 грн", "350 $ (≈ 15 800 грн)"
     */
    private function price(Listing $listing): string
    {
        if ($listing->price === null) {
            return '<b>'.__('card.price_unknown').'</b>';
        }

        $price = '<b>'.trim($this->money($listing->price).' '.$listing->currency?->sign()).'</b>';
        $rate = $listing->currency !== null ? $this->rates->uahPer($listing->currency) : null;
        if ($listing->currency === Currency::Uah || $rate === null) {
            return $price;
        }

        return "{$price} (≈ {$this->money((int) round($listing->price * $rate, -2))} ".Currency::Uah->sign().')';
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
