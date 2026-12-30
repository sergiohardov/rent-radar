<?php

namespace App\Telegram;

use App\Enums\Currency;
use App\Enums\EditScreen;
use App\Models\SearchDraft;
use App\Services\Descriptions\Description;
use Illuminate\Support\Str;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The message where a person changes a search by buttons. First come all the conditions, each with its
 * present value, and behind a button there are only the values of that condition. What a button sends
 * comes from Telegram and may be made up: a value that is not offered changes nothing.
 */
final class ConditionsPanel
{
    /** What a button sends => from and to how many rooms */
    private const ROOMS = [
        '1' => [1, 1],
        '2' => [2, 2],
        '3' => [3, 3],
        '4+' => [4, null],
    ];

    private const NO_LIMIT = 'any';

    private const PRICES_IN_HRYVNIAS = [8000, 10000, 12000, 15000, 18000, 20000, 25000, 30000, 40000];

    /** In dollars and in euros */
    private const PRICES = [200, 300, 400, 500, 600, 700, 800, 1000, 1500];

    private const PRICES_IN_ROW = 3;

    public function __construct(
        private readonly DraftMessage $message,
        private readonly SearchSummary $summary,
    ) {}

    /**
     * Telegram HTML.
     */
    public function text(SearchDraft $draft, EditScreen $screen): string
    {
        return match ($screen) {
            EditScreen::Conditions => $this->conditionsText($draft),
            EditScreen::Rooms => __('conditions.rooms.ask'),
            EditScreen::Price => __('conditions.price.ask', [
                // Not one of the offered ones
                'example' => $this->money($this->current($draft)->currency === Currency::Uah ? 17500 : 450, $this->current($draft)->currency),
            ]),
        };
    }

    public function buttons(SearchDraft $draft, EditScreen $screen): InlineKeyboardMarkup
    {
        $current = $this->current($draft);
        $back = [$this->button(__('conditions.back'), "draft:conditions:{$draft->id}")];

        $rows = match ($screen) {
            EditScreen::Conditions => [
                [
                    $this->button($this->roomsText($current), "draft:condition:{$draft->id}:".EditScreen::Rooms->value),
                    $this->button($this->priceText($current), "draft:condition:{$draft->id}:".EditScreen::Price->value),
                ],
                $this->endRow($draft),
            ],
            EditScreen::Rooms => [...$this->roomsRows($draft, $current), $back],
            EditScreen::Price => [...$this->priceRows($draft, $current), $back],
        };

        return array_reduce($rows, fn (InlineKeyboardMarkup $markup, array $row) => $markup->addRow(...$row), new InlineKeyboardMarkup);
    }

    public function withRooms(Description $current, string $rooms): Description
    {
        return match (true) {
            $rooms === self::NO_LIMIT => $current->withRooms(null, null),
            isset(self::ROOMS[$rooms]) => $current->withRooms(...self::ROOMS[$rooms]),
            default => $current,
        };
    }

    public function withPrice(Description $current, string $price): Description
    {
        return match (true) {
            $price === self::NO_LIMIT => $current->withPrice(null),
            in_array($price, array_map(strval(...), $this->prices($current->currency)), true) => $current->withPrice((int) $price),
            default => $current,
        };
    }

    private function conditionsText(SearchDraft $draft): string
    {
        $changes = $this->changes($draft);

        return __('conditions.ask').($changes === [] ? '' : "\n\n<b>".__('conditions.changes')."</b>\n".implode("\n", $changes));
    }

    /**
     * "• Ціна: до 15 000 грн → до 18 000 грн". A new search has no old values to compare with.
     *
     * @return list<string>
     */
    private function changes(SearchDraft $draft): array
    {
        if ($draft->search === null || $draft->city === null) {
            return [];
        }

        $was = $this->summary->conditions($draft->search);
        $now = $this->summary->conditions($this->current($draft)->search($draft->city));

        $changes = [];
        foreach (array_diff_assoc($now, $was) as $condition => $line) {
            $changes[] = "• {$was[$condition]} → ".Str::after($line, ': ');
        }

        return $changes;
    }

    /**
     * @return list<InlineKeyboardButton>
     */
    private function endRow(SearchDraft $draft): array
    {
        $cancel = "draft:cancel:{$draft->id}";
        if (! $this->isChanged($draft)) {
            return [$this->button(__('conditions.close'), $cancel)];
        }

        return [
            new InlineKeyboardButton(
                __('conditions.save'),
                callback_data: "draft:confirm:{$draft->id}:{$draft->version()}",
                style: ButtonStyle::PRIMARY,
            ),
            $this->message->button('cancel', $draft),
        ];
    }

    /**
     * Whether there is something to save: a new search always, a change unless the old values are back.
     */
    private function isChanged(SearchDraft $draft): bool
    {
        return $draft->search === null || $this->current($draft) != Description::of($draft->search);
    }

    /**
     * @return list<list<InlineKeyboardButton>>
     */
    private function roomsRows(SearchDraft $draft, Description $current): array
    {
        $range = [$current->roomsMin, $current->roomsMax];
        $action = "draft:set-rooms:{$draft->id}";

        $rooms = [];
        foreach (self::ROOMS as $value => $offered) {
            $rooms[] = $this->button((string) $value, "{$action}:{$value}", isChosen: $offered === $range);
        }

        return [
            $rooms,
            [$this->button(__('conditions.rooms.no_limit'), "{$action}:".self::NO_LIMIT, isChosen: $range === [null, null])],
        ];
    }

    /**
     * @return list<list<InlineKeyboardButton>>
     */
    private function priceRows(SearchDraft $draft, Description $current): array
    {
        $action = "draft:set-price:{$draft->id}";
        $isInHryvnias = $current->currency === Currency::Uah;

        $prices = array_map(fn (int $price) => $this->button(
            // Everybody knows the hryvnia, and three buttons with its sign do not fit in a row
            $isInHryvnias ? $this->number($price) : $this->money($price, $current->currency),
            "{$action}:{$price}",
            isChosen: $price === $current->priceMax,
        ), $this->prices($current->currency));

        return [
            ...array_chunk($prices, self::PRICES_IN_ROW),
            [$this->button(__('conditions.price.no_limit'), "{$action}:".self::NO_LIMIT, isChosen: $current->priceMax === null)],
        ];
    }

    /**
     * @return non-empty-list<int>
     */
    private function prices(Currency $currency): array
    {
        return $currency === Currency::Uah ? self::PRICES_IN_HRYVNIAS : self::PRICES;
    }

    private function roomsText(Description $current): string
    {
        [$min, $max] = [$current->roomsMin, $current->roomsMax];

        return __('conditions.rooms.'.match (true) {
            $min === null && $max === null => 'any',
            $min === null => 'max',
            $max === null => 'min',
            $min === $max => 'exact',
            default => 'between',
        }, ['min' => $min, 'max' => $max]);
    }

    private function priceText(Description $current): string
    {
        return $current->priceMax === null
            ? __('conditions.price.any')
            : __('conditions.price.max', ['price' => $this->money($current->priceMax, $current->currency)]);
    }

    private function money(int $amount, Currency $currency): string
    {
        return "{$this->number($amount)} {$currency->sign()}";
    }

    private function number(int $value): string
    {
        return number_format($value, thousands_separator: ' ');
    }

    private function button(string $text, string $data, bool $isChosen = false): InlineKeyboardButton
    {
        // The mark is for the apps that do not know colors of buttons yet
        return $isChosen
            ? new InlineKeyboardButton("✓ {$text}", callback_data: $data, style: ButtonStyle::PRIMARY)
            : new InlineKeyboardButton($text, callback_data: $data);
    }

    private function current(SearchDraft $draft): Description
    {
        $current = $draft->current();
        assert($current !== null);

        return $current;
    }
}
