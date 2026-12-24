<?php

namespace App\Telegram;

use App\Descriptions\Description;
use App\Models\SearchDraft;
use App\Money\Currency;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The message where a person changes a search by buttons: its text, its buttons and what each of them means.
 */
final class EditPanel
{
    /** What a button sends => from and to how many rooms */
    private const ROOMS = [
        '1' => [1, 1],
        '2' => [2, 2],
        '3' => [3, 3],
        '4+' => [4, null],
        'any' => [null, null],
    ];

    private const NO_LIMIT = 'any';

    /** The same as for a price in words, see AiDescriptionReader */
    private const MAX_PRICE = 10_000_000;

    public function __construct(
        private readonly DraftMessage $message,
        private readonly SearchSummary $summary,
    ) {}

    /**
     * Telegram HTML.
     */
    public function text(SearchDraft $draft): string
    {
        assert($draft->city !== null);

        return implode("\n\n", [
            '<b>'.__('edit.title').'</b>',
            $this->summary->details($this->current($draft)->search($draft->city)),
            __('edit.hint').($this->isChanged($draft) ? "\n".__('edit.save_hint') : ''),
        ]);
    }

    public function buttons(SearchDraft $draft): InlineKeyboardMarkup
    {
        $current = $this->current($draft);

        $rooms = [];
        foreach (self::ROOMS as $value => $range) {
            $rooms[] = $this->button(
                $value === self::NO_LIMIT ? __('edit.rooms.any') : (string) $value,
                "draft:rooms:{$draft->id}:{$value}",
                isChosen: $range === [$current->roomsMin, $current->roomsMax],
            );
        }

        $prices = [];
        foreach ($this->prices($current) as $value => $text) {
            $prices[] = $this->button($text, "draft:price:{$draft->id}:{$value}");
        }

        $cancel = $this->message->button('cancel', $draft);
        $save = $this->button(__('edit.save'), "draft:confirm:{$draft->id}:{$draft->version()}");

        return (new InlineKeyboardMarkup)
            ->addRow(...$rooms)
            ->addRow(...$prices)
            ->addRow($this->button(
                __('edit.price.any'), "draft:price:{$draft->id}:".self::NO_LIMIT, isChosen: $current->priceMax === null,
            ))
            ->addRow(...($this->isChanged($draft) ? [$save, $cancel] : [$cancel]));
    }

    /**
     * What a button sends comes from Telegram and may be made up, then nothing changes.
     */
    public function withRooms(Description $current, string $rooms): Description
    {
        return isset(self::ROOMS[$rooms]) ? $current->withRooms(...self::ROOMS[$rooms]) : $current;
    }

    public function withPrice(Description $current, string $price): Description
    {
        if ($price === self::NO_LIMIT) {
            return $current->withPrice(null);
        }

        // Under an old message there may be other buttons than for the price as it is now
        if (! isset($this->prices($current)[$price])) {
            return $current;
        }

        // "+500" is added to the price, "15000" becomes the price
        $sum = ($current->priceMax ?? 0) + (int) $price;

        // Down to zero there is nothing to look for
        return $sum > 0 && $sum <= self::MAX_PRICE ? $current->withPrice($sum) : $current;
    }

    /**
     * @return array<int|string, string> what a button sends => what is written on it
     */
    private function prices(Description $current): array
    {
        [$steps, $starts] = match ($current->currency) {
            Currency::Uah => [[-1000, -500, 500, 1000], [10000, 15000, 20000, 30000]],
            Currency::Usd, Currency::Eur => [[-50, -10, 10, 50], [300, 400, 500, 700]],
        };
        $number = fn (int $price) => number_format(abs($price), thousands_separator: ' ');

        $buttons = [];
        if ($current->priceMax === null) {
            foreach ($starts as $price) {
                $buttons[$price] = __('edit.price.to', ['price' => $number($price)]);
            }

            return $buttons;
        }

        foreach ($steps as $step) {
            $buttons[sprintf('%+d', $step)] = ($step < 0 ? '−' : '+').$number($step);
        }

        return $buttons;
    }

    private function button(string $text, string $data, bool $isChosen = false): InlineKeyboardButton
    {
        // The mark is for the apps that do not know colors of buttons yet
        return $isChosen
            ? new InlineKeyboardButton("✓ {$text}", callback_data: $data, style: ButtonStyle::PRIMARY)
            : new InlineKeyboardButton($text, callback_data: $data);
    }

    /**
     * Whether there is something to save: a new search always, a change after the first press.
     */
    private function isChanged(SearchDraft $draft): bool
    {
        return $draft->description !== null;
    }

    private function current(SearchDraft $draft): Description
    {
        $current = $draft->current();
        assert($current !== null);

        return $current;
    }
}
