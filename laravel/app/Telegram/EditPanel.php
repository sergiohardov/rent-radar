<?php

namespace App\Telegram;

use App\Enums\Currency;
use App\Enums\EditTab;
use App\Models\City;
use App\Models\SearchDraft;
use App\Services\Descriptions\Description;
use Closure;
use Illuminate\Support\Collection;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * The message where a person changes a search by buttons: its text, its buttons and what each
 * of them means. What a button sends comes from Telegram and may be made up, or be under an
 * old message: when there is no such button now, nothing changes.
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

    private const NOT_FIRST = 'not-first';

    private const NOT_LAST = 'not-last';

    /** The highest price, floor and area are the same as in words, see AiDescriptionReader */
    private const MAX_PRICE = 10_000_000;

    private const MAX_FLOOR = 100;

    private const MIN_AREA = 10;

    private const MAX_AREA = 1_000;

    public function __construct(
        private readonly DraftMessage $message,
        private readonly SearchSummary $summary,
    ) {}

    /**
     * Telegram HTML.
     */
    public function text(SearchDraft $draft, EditTab $tab): string
    {
        assert($draft->city !== null);

        return implode("\n\n", [
            '<b>'.__('edit.title').'</b>',
            $this->summary->details($this->current($draft)->search($draft->city)),
            __($tab === EditTab::City && $this->current($draft)->places !== [] ? 'edit.city_hint' : 'edit.hint').($this->isChanged($draft) ? "\n".__('edit.save_hint') : ''),
        ]);
    }

    public function buttons(SearchDraft $draft, EditTab $tab): InlineKeyboardMarkup
    {
        $current = $this->current($draft);
        $cancel = $this->message->button('cancel', $draft);
        $save = $this->button(__('edit.save'), "draft:confirm:{$draft->id}:{$draft->version()}");

        $rows = [
            [
                $this->button(__('edit.tabs.rooms'), "draft:edit:{$draft->id}", isChosen: $tab === EditTab::RoomsAndPrice),
                $this->button(__('edit.tabs.floor'), "draft:edit-floor:{$draft->id}", isChosen: $tab === EditTab::FloorAndArea),
                // While there is one city, there is nothing to choose
                ...($this->cities()->count() > 1 ? [$this->button(__('edit.tabs.city'), "draft:edit-city:{$draft->id}", isChosen: $tab === EditTab::City)] : []),
            ],
            ...match ($tab) {
                EditTab::RoomsAndPrice => $this->roomsAndPrice($draft, $current),
                EditTab::FloorAndArea => $this->floorAndArea($draft, $current),
                EditTab::City => $this->cityRows($draft),
            },
            $this->isChanged($draft) ? [$save, $cancel] : [$cancel],
        ];

        return array_reduce($rows, fn (InlineKeyboardMarkup $markup, array $row) => $markup->addRow(...$row), new InlineKeyboardMarkup);
    }

    public function withRooms(Description $current, string $rooms): Description
    {
        return isset(self::ROOMS[$rooms]) ? $current->withRooms(...self::ROOMS[$rooms]) : $current;
    }

    public function withPrice(Description $current, string $price): Description
    {
        return match (true) {
            $price === self::NO_LIMIT => $current->withPrice(null),
            isset($this->prices($current)[$price]) => $current->withPrice(
                $this->moved($current->priceMax, (int) $price, $this->priceStep($current->currency), self::MAX_PRICE),
            ),
            default => $current,
        };
    }

    public function withFloor(Description $current, string $floor): Description
    {
        [$min, $max, $notLast] = [$current->floorMin, $current->floorMax, $current->notLastFloor];

        return match (true) {
            $floor === self::NO_LIMIT => $current->withFloor(null, null, false),
            $floor === self::NOT_LAST => $current->withFloor($min, $max, ! $notLast),
            // "Up to the 1st floor, but not the 1st" is nothing at all
            $floor === self::NOT_FIRST && $max !== null && $max < 2 => $current,
            $floor === self::NOT_FIRST => $current->withFloor($min === 2 ? null : 2, $max, $notLast),
            isset($this->floors($current)[$floor]) => $current->withFloor(
                $min, $this->moved($max, (int) $floor, $min ?? 1, self::MAX_FLOOR), $notLast,
            ),
            default => $current,
        };
    }

    public function withArea(Description $current, string $area): Description
    {
        return match (true) {
            $area === self::NO_LIMIT => $current->withArea(null, null),
            isset($this->areas($current)[$area]) => $current->withArea(
                $this->moved($current->areaMin, (int) $area, self::MIN_AREA, $current->areaMax ?? self::MAX_AREA), $current->areaMax,
            ),
            default => $current,
        };
    }

    /**
     * @return list<list<InlineKeyboardButton>>
     */
    private function roomsAndPrice(SearchDraft $draft, Description $current): array
    {
        $rooms = [];
        foreach (self::ROOMS as $value => $range) {
            $rooms[] = $this->button(
                $value === self::NO_LIMIT ? __('edit.rooms.any') : (string) $value,
                "draft:rooms:{$draft->id}:{$value}",
                isChosen: $range === [$current->roomsMin, $current->roomsMax],
            );
        }

        return [
            $rooms,
            $this->row("draft:price:{$draft->id}", $this->prices($current)),
            [$this->button(__('edit.price.any'), "draft:price:{$draft->id}:".self::NO_LIMIT, isChosen: $current->priceMax === null)],
        ];
    }

    /**
     * @return list<list<InlineKeyboardButton>>
     */
    private function floorAndArea(SearchDraft $draft, Description $current): array
    {
        $floor = "draft:floor:{$draft->id}";
        $area = "draft:area:{$draft->id}";

        return [
            [
                $this->button(__('edit.floor.not_first'), "{$floor}:".self::NOT_FIRST, isChosen: $current->floorMin === 2),
                $this->button(__('edit.floor.not_last'), "{$floor}:".self::NOT_LAST, isChosen: $current->notLastFloor),
            ],
            $this->row($floor, $this->floors($current)),
            [$this->button(
                __('edit.floor.any'), "{$floor}:".self::NO_LIMIT,
                isChosen: $current->floorMin === null && $current->floorMax === null && ! $current->notLastFloor,
            )],
            $this->row($area, $this->areas($current)),
            [$this->button(
                __('edit.area.any'), "{$area}:".self::NO_LIMIT,
                isChosen: $current->areaMin === null && $current->areaMax === null,
            )],
        ];
    }

    /**
     * @return list<list<InlineKeyboardButton>>
     */
    private function cityRows(SearchDraft $draft): array
    {
        return array_values($this->cities()
            ->map(fn (City $city) => $this->button($city->name, "draft:to-city:{$draft->id}:{$city->id}", isChosen: $city->id === $draft->city_id))
            ->chunk(2)
            ->map(fn (Collection $row) => array_values($row->all()))
            ->all());
    }

    /**
     * Where the bot can search.
     *
     * @return Collection<int, City>
     */
    private function cities(): Collection
    {
        return City::searchable()->orderBy('name')->get();
    }

    /**
     * @return array<int|string, string> what a button sends => what is written on it
     */
    private function prices(Description $current): array
    {
        $step = $this->priceStep($current->currency);
        $starts = $current->currency === Currency::Uah ? [10000, 15000, 20000, 30000] : [300, 400, 500, 700];

        return $current->priceMax === null
            ? $this->starts($starts, fn (string $price) => __('edit.price.to', ['price' => $price]))
            : $this->steps($current->currency === Currency::Uah ? [$step, 1000] : [$step, 50], fn (string $step) => $step);
    }

    private function priceStep(Currency $currency): int
    {
        return $currency === Currency::Uah ? 500 : 10;
    }

    /**
     * The highest floor.
     *
     * @return array<int|string, string>
     */
    private function floors(Description $current): array
    {
        return $current->floorMax === null
            // "From the 4th" came in words, then "up to the 3rd" is not offered
            ? $this->starts(
                array_filter([3, 5, 9, 16], fn (int $floor) => $floor >= ($current->floorMin ?? 1)),
                fn (string $floor) => __('edit.floor.to', ['floor' => $floor]),
            )
            : $this->steps([1, 5], fn (string $step) => __('edit.floor.step', ['step' => $step]));
    }

    /**
     * The smallest area. The largest one is named rarely, and only in words.
     *
     * @return array<int|string, string>
     */
    private function areas(Description $current): array
    {
        return $current->areaMin === null
            ? $this->starts(
                array_filter([30, 40, 50, 60], fn (int $area) => $area <= ($current->areaMax ?? self::MAX_AREA)),
                fn (string $area) => __('edit.area.from', ['area' => $area]),
            )
            : $this->steps([5, 10], fn (string $step) => __('edit.area.step', ['step' => $step]));
    }

    /**
     * There is no limit yet: a button sends the limit itself, "15000".
     *
     * @param  array<int>  $values
     * @param  Closure(string): string  $text
     * @return array<int|string, string>
     */
    private function starts(array $values, Closure $text): array
    {
        $buttons = [];
        foreach ($values as $value) {
            $buttons[$value] = $text($this->number($value));
        }

        return $buttons;
    }

    /**
     * There is a limit: a button sends how to move it, "-500" or "+500".
     *
     * @param  array{int, int}  $steps  the smaller and the larger one
     * @param  Closure(string): string  $text
     * @return array<int|string, string>
     */
    private function steps(array $steps, Closure $text): array
    {
        [$small, $large] = $steps;

        $buttons = [];
        foreach ([-$large, -$small, $small, $large] as $step) {
            $buttons[sprintf('%+d', $step)] = $text(($step < 0 ? '−' : '+').$this->number(abs($step)));
        }

        return $buttons;
    }

    /**
     * @param  int|null  $limit  null when there is none, then the button has sent the limit itself
     */
    private function moved(?int $limit, int $value, int $lowest, int $highest): int
    {
        if ($limit === null) {
            return $value;
        }

        // A limit that came in words may be beyond the ends already: do not jump back to them
        return max(min($limit, $lowest), min(max($limit, $highest), $limit + $value));
    }

    private function number(int $value): string
    {
        return number_format($value, thousands_separator: ' ');
    }

    /**
     * @param  array<int|string, string>  $buttons
     * @return list<InlineKeyboardButton>
     */
    private function row(string $action, array $buttons): array
    {
        return array_map(
            fn (int|string $value, string $text) => $this->button($text, "{$action}:{$value}"),
            array_keys($buttons),
            $buttons,
        );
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
