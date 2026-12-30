<?php

namespace App\Telegram;

use App\Enums\Currency;
use App\Enums\EditScreen;
use App\Models\City;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Services\Descriptions\DescribedWish;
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

    public const NO_LIMIT = 'any';

    private const PRICES_IN_HRYVNIAS = [8000, 10000, 12000, 15000, 18000, 20000, 25000, 30000, 40000];

    /** In dollars and in euros */
    private const PRICES = [200, 300, 400, 500, 600, 700, 800, 1000, 1500];

    private const PRICES_IN_ROW = 3;

    private const NOT_FIRST = 'not-first';

    private const NOT_LAST = 'not-last';

    /** The highest floor */
    private const FLOORS = [3, 5, 9, 10, 16];

    /** The smallest area. The largest one is named rarely, and only in words */
    private const AREAS = [30, 40, 50, 60, 80];

    private const CITIES_IN_ROW = 2;

    private const REQUIRED = 'required';

    private const OPTIONAL = 'optional';

    private const REMOVED = 'removed';

    /** Telegram cuts a longer text when there are two buttons in a row */
    private const HALF_OF_ROW = 20;

    /** And so when there is one */
    private const ROW = 40;

    public function __construct(
        private readonly DraftMessage $message,
        private readonly SearchInShort $short,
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
                'example' => $this->short->money($this->current($draft)->currency === Currency::Uah ? 17500 : 450, $this->current($draft)->currency),
            ]),
            EditScreen::Floor => __('conditions.floor.ask', ['now' => $this->short->floor($this->search($draft))]),
            EditScreen::Area => __('conditions.area.ask'),
            EditScreen::City => __('conditions.city.ask')
                .($this->current($draft)->places === [] ? '' : "\n\n".__('conditions.city.places_go')),
            EditScreen::Places => __('conditions.places.ask'),
            EditScreen::Wishes => __($this->current($draft)->wishes === [] ? 'conditions.wishes.none' : 'conditions.wishes.ask'),
        };
    }

    public function buttons(SearchDraft $draft, EditScreen $screen): InlineKeyboardMarkup
    {
        $current = $this->current($draft);
        $texts = $this->short->conditions($this->search($draft));
        $back = [$this->button(__('conditions.back'), "draft:conditions:{$draft->id}")];

        $rows = match ($screen) {
            EditScreen::Conditions => [
                ...$this->pair(
                    $this->condition($draft, EditScreen::Rooms, $texts['rooms']),
                    $this->condition($draft, EditScreen::Price, $texts['price']),
                ),
                ...$this->pair(
                    $this->condition($draft, EditScreen::Floor, $texts['floor']),
                    $this->condition($draft, EditScreen::Area, $texts['area']),
                ),
                ...$this->pair(
                    $this->condition($draft, EditScreen::City, __('conditions.city.label', ['city' => $draft->city?->name])),
                    $this->condition($draft, EditScreen::Places, $this->placesOnButton($this->short->placeNames($this->search($draft)))),
                ),
                [$this->condition($draft, EditScreen::Wishes, $current->wishes === []
                    ? __('conditions.wishes.any')
                    : __('conditions.wishes.count', ['count' => count($current->wishes)]))],
                $this->endRow($draft),
            ],
            EditScreen::Rooms => [...$this->roomsRows($draft, $current), $back],
            EditScreen::Price => [...$this->priceRows($draft, $current), $back],
            EditScreen::Floor => [...$this->floorRows($draft, $current), $back],
            EditScreen::Area => [...$this->areaRows($draft, $current), $back],
            EditScreen::City => [...$this->cityRows($draft), $back],
            EditScreen::Places => [...$this->placeRows($draft), $back],
            EditScreen::Wishes => [...$this->wishRows($draft, $current), $back],
        };

        // Say, the person wants to live from the 20th floor up: no highest floor is offered then
        return $this->keyboard(array_filter($rows, fn (array $row) => $row !== []));
    }

    /**
     * One wish in full: on a button it may be cut. Telegram HTML.
     */
    public function wishText(DescribedWish $wish): string
    {
        return e($wish->wish);
    }

    /**
     * What can be done with it.
     *
     * @param  int  $number  in the list of the search, from 0
     */
    public function wishButtons(SearchDraft $draft, DescribedWish $wish, int $number): InlineKeyboardMarkup
    {
        $button = fn (string $value, bool $isChosen = false) => $this->button(
            __("conditions.wishes.buttons.{$value}"),
            "draft:set-wish:{$draft->id}:{$draft->version()}:{$number}:{$value}",
            $isChosen,
        );

        return $this->keyboard([
            [$button(self::REQUIRED, isChosen: $wish->required), $button(self::OPTIONAL, isChosen: ! $wish->required)],
            [$button(self::REMOVED)],
            [$this->button(__('conditions.back'), "draft:condition:{$draft->id}:".EditScreen::Wishes->value)],
        ]);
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

    public function withFloor(Description $current, string $floor): Description
    {
        [$min, $max, $notLast] = [$current->floorMin, $current->floorMax, $current->notLastFloor];

        return match (true) {
            $floor === self::NO_LIMIT => $current->withFloor(null, null, false),
            $floor === self::NOT_LAST => $current->withFloor($min, $max, ! $notLast),
            // "Up to the 1st floor, but not the 1st" is nothing at all
            $floor === self::NOT_FIRST && $max !== null && $max < 2 => $current,
            $floor === self::NOT_FIRST => $current->withFloor($min === 2 ? null : 2, $max, $notLast),
            // The second press on the same one takes it away
            in_array($floor, array_map(strval(...), $this->floors($current)), true) => $current->withFloor(
                $min, (int) $floor === $max ? null : (int) $floor, $notLast,
            ),
            default => $current,
        };
    }

    public function withArea(Description $current, string $area): Description
    {
        return match (true) {
            $area === self::NO_LIMIT => $current->withArea(null, null),
            in_array($area, array_map(strval(...), $this->areas($current)), true) => $current->withArea((int) $area, $current->areaMax),
            default => $current,
        };
    }

    /**
     * @param  int  $number  in the list of the search, from 0
     */
    public function withWish(Description $current, int $number, string $value): Description
    {
        $wishes = $current->wishes;
        $wish = $wishes[$number] ?? null;

        return match (true) {
            $wish === null || $value === $this->importance($wish) => $current,
            $value === self::REMOVED => $current->withWishes(array_values(array_diff_key($wishes, [$number => true]))),
            in_array($value, [self::REQUIRED, self::OPTIONAL], true) => $current->withWishes(
                array_values(array_replace($wishes, [$number => $wish->withRequired($value === self::REQUIRED)])),
            ),
            default => $current,
        };
    }

    /**
     * How much a wish matters, as its button sends it.
     */
    public function importance(DescribedWish $wish): string
    {
        return $wish->required ? self::REQUIRED : self::OPTIONAL;
    }

    private function conditionsText(SearchDraft $draft): string
    {
        // A new search has no old values to compare with
        $changes = $draft->search === null ? null : $this->short->changes($draft->search, $this->search($draft));

        return __('conditions.ask').($changes === null ? '' : "\n\n{$changes}");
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
            $isInHryvnias ? $this->short->number($price) : $this->short->money($price, $current->currency),
            "{$action}:{$price}",
            isChosen: $price === $current->priceMax,
        ), $this->prices($current->currency));

        return [
            ...array_chunk($prices, self::PRICES_IN_ROW),
            [$this->button(__('conditions.price.no_limit'), "{$action}:".self::NO_LIMIT, isChosen: $current->priceMax === null)],
        ];
    }

    /**
     * @return list<list<InlineKeyboardButton>>
     */
    private function floorRows(SearchDraft $draft, Description $current): array
    {
        $action = "draft:set-floor:{$draft->id}";

        return [
            [
                $this->button(__('conditions.floor.buttons.not_first'), "{$action}:".self::NOT_FIRST, isChosen: $current->floorMin === 2),
                $this->button(__('conditions.floor.buttons.not_last'), "{$action}:".self::NOT_LAST, isChosen: $current->notLastFloor),
            ],
            array_map(fn (int $floor) => $this->button(
                __('conditions.floor.max', ['max' => $floor]), "{$action}:{$floor}", isChosen: $floor === $current->floorMax,
            ), $this->floors($current)),
            [$this->button(
                __('conditions.floor.no_limit'), "{$action}:".self::NO_LIMIT,
                isChosen: $current->floorMin === null && $current->floorMax === null && ! $current->notLastFloor,
            )],
        ];
    }

    /**
     * @return list<list<InlineKeyboardButton>>
     */
    private function areaRows(SearchDraft $draft, Description $current): array
    {
        $action = "draft:set-area:{$draft->id}";

        return [
            array_map(fn (int $area) => $this->button(
                __('conditions.area.button', ['area' => $area]), "{$action}:{$area}", isChosen: $area === $current->areaMin,
            ), $this->areas($current)),
            [$this->button(
                __('conditions.area.no_limit'), "{$action}:".self::NO_LIMIT,
                isChosen: $current->areaMin === null && $current->areaMax === null,
            )],
        ];
    }

    /**
     * @return list<list<InlineKeyboardButton>>
     */
    private function cityRows(SearchDraft $draft): array
    {
        return array_chunk(array_values(City::searchable()->orderBy('name')->take(DraftMessage::CITIES)->get()
            ->map(fn (City $city) => $this->button(
                $city->name, "draft:set-city:{$draft->id}:{$city->id}", isChosen: $city->id === $draft->city_id,
            ))
            ->all()), self::CITIES_IN_ROW);
    }

    /**
     * @return list<list<InlineKeyboardButton>>
     */
    private function placeRows(SearchDraft $draft): array
    {
        $rows = [];
        foreach ($this->short->placeNames($this->search($draft)) as $number => $name) {
            $rows[] = [$this->button(
                __('conditions.places.remove', ['place' => $name]), "draft:drop-place:{$draft->id}:{$draft->version()}:{$number}",
            )];
        }

        return $rows;
    }

    /**
     * @return list<list<InlineKeyboardButton>>
     */
    private function wishRows(SearchDraft $draft, Description $current): array
    {
        $rows = [];
        foreach ($current->wishes as $number => $wish) {
            $importance = $this->short->importance($wish->required);
            $text = fn (string $name) => __('conditions.wishes.button', ['wish' => $name, 'importance' => $importance]);
            // One sign is for "…"
            $room = self::ROW - mb_strlen($text('')) - 1;

            $rows[] = [$this->button(
                $text(mb_strlen($wish->wish) > $room + 1 ? Str::limit($wish->wish, $room, '…') : $wish->wish),
                "draft:wish:{$draft->id}:{$draft->version()}:{$number}",
            )];
        }

        return $rows;
    }

    /**
     * On a button, where a long list would be cut in the middle of a name.
     *
     * @param  list<string>  $names
     */
    private function placesOnButton(array $names): string
    {
        $text = $this->short->places($names);

        return count($names) > 1 && mb_strlen($text) > self::ROW
            ? $this->short->places([__('conditions.places.more', ['place' => $names[0], 'count' => count($names) - 1])])
            : $text;
    }

    /**
     * "From the 4th" came in words, then "up to the 3rd" is not offered.
     *
     * @return list<int>
     */
    private function floors(Description $current): array
    {
        return array_values(array_filter(self::FLOORS, fn (int $floor) => $floor >= ($current->floorMin ?? 1)));
    }

    /**
     * @return list<int>
     */
    private function areas(Description $current): array
    {
        return array_values(array_filter(self::AREAS, fn (int $area) => $current->areaMax === null || $area <= $current->areaMax));
    }

    /**
     * @return non-empty-list<int>
     */
    private function prices(Currency $currency): array
    {
        return $currency === Currency::Uah ? self::PRICES_IN_HRYVNIAS : self::PRICES;
    }

    /**
     * Two conditions in a row, or each in its own when one of them is long.
     *
     * @return list<list<InlineKeyboardButton>>
     */
    private function pair(InlineKeyboardButton $one, InlineKeyboardButton $other): array
    {
        return max(mb_strlen($one->text), mb_strlen($other->text)) > self::HALF_OF_ROW ? [[$one], [$other]] : [[$one, $other]];
    }

    /**
     * A condition with its present value, it opens the others.
     */
    private function condition(SearchDraft $draft, EditScreen $screen, string $text): InlineKeyboardButton
    {
        return $this->button($text, "draft:condition:{$draft->id}:{$screen->value}");
    }

    /**
     * @param  array<list<InlineKeyboardButton>>  $rows
     */
    private function keyboard(array $rows): InlineKeyboardMarkup
    {
        return array_reduce($rows, fn (InlineKeyboardMarkup $markup, array $row) => $markup->addRow(...$row), new InlineKeyboardMarkup);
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

    private function search(SearchDraft $draft): Search
    {
        assert($draft->city !== null);

        return $this->current($draft)->search($draft->city);
    }
}
