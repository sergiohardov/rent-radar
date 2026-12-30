<?php

namespace App\Telegram;

use App\Enums\Currency;
use App\Enums\EditScreen;
use App\Models\City;
use App\Models\SearchDraft;
use App\Models\SearchPlace;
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
            EditScreen::Floor => __('conditions.floor.ask', ['now' => $this->floorText($this->current($draft))]),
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
        $texts = $this->texts($current);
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
                    $this->condition($draft, EditScreen::Places, $this->placesInShort($this->placeNames($draft, $current))),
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
            EditScreen::Places => [...$this->placeRows($draft, $current), $back],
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

        [$oldTexts, $newTexts] = [$this->texts(Description::of($draft->search)), $this->texts($this->current($draft))];

        $changes = [];
        foreach (array_diff_assoc($now, $was) as $condition => $line) {
            $isOnButton = ($oldTexts[$condition] ?? null) !== ($newTexts[$condition] ?? null);
            // The same words as on the button. "Without euro two-room flats" is only in the summary
            [$from, $to] = $isOnButton ? [$oldTexts[$condition], $newTexts[$condition]] : [$was[$condition], $line];

            $changes[] = "• {$from} → ".Str::after($to, ': ');
        }

        [$oldPlaces, $newPlaces] = [$this->placeNames($draft, Description::of($draft->search)), $this->placeNames($draft, $this->current($draft))];
        if ($oldPlaces !== $newPlaces) {
            // The names came from the person
            $changes[] = e('• '.$this->placesText($oldPlaces).' → '.Str::after($this->placesText($newPlaces), ': '));
        }

        return [...$changes, ...$this->wishChanges(Description::of($draft->search)->wishes, $this->current($draft)->wishes)];
    }

    /**
     * "• Можна з котом: обов'язково → бажано", "• Є балкон: додано, бажано", "• Є ліфт: прибрано".
     *
     * @param  list<DescribedWish>  $old
     * @param  list<DescribedWish>  $new
     * @return list<string>
     */
    private function wishChanges(array $old, array $new): array
    {
        // The other answer to the same question is another wish: without furniture, not with it
        $byMeaning = fn (array $wishes) => array_column(array_map(
            fn (DescribedWish $wish) => [Str::lower($wish->question).$wish->expected->value, $wish], $wishes,
        ), 1, 0);
        [$old, $new] = [$byMeaning($old), $byMeaning($new)];

        $changes = [];
        foreach ($old + $new as $meaning => $wish) {
            [$was, $now] = [$old[$meaning] ?? null, $new[$meaning] ?? null];
            if ($was?->required === $now?->required) {
                continue;
            }

            $changes[] = '• '.__('conditions.wishes.changes.'.match (true) {
                $was === null => 'added',
                $now === null => 'removed',
                default => 'importance',
            }, [
                'wish' => e($wish->wish),
                'was' => $was === null ? '' : $this->importanceText($was),
                'now' => $now === null ? '' : $this->importanceText($now),
            ]);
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
    private function placeRows(SearchDraft $draft, Description $current): array
    {
        $rows = [];
        foreach ($this->placeNames($draft, $current) as $number => $name) {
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
            $importance = $this->importanceText($wish);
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

    private function importanceText(DescribedWish $wish): string
    {
        return __("conditions.wishes.importance.{$this->importance($wish)}");
    }

    /**
     * Without markup: a button takes none.
     *
     * @return list<string> in the order of the search
     */
    private function placeNames(SearchDraft $draft, Description $description): array
    {
        assert($draft->city !== null);

        return array_values($description->search($draft->city)->places->map(function (SearchPlace $place) {
            $name = html_entity_decode($this->summary->placeName($place), ENT_QUOTES);

            return $place->wanted ? $name : __('conditions.places.except', ['place' => $name]);
        })->all());
    }

    /**
     * @param  list<string>  $names
     */
    private function placesText(array $names): string
    {
        return __('conditions.places.label', ['places' => $names === [] ? __('conditions.places.any') : implode(', ', $names)]);
    }

    /**
     * On a button, where a long list would be cut in the middle of a name.
     *
     * @param  list<string>  $names
     */
    private function placesInShort(array $names): string
    {
        $text = $this->placesText($names);

        return count($names) > 1 && mb_strlen($text) > self::ROW
            ? $this->placesText([__('conditions.places.more', ['place' => $names[0], 'count' => count($names) - 1])])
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
     * What is on the buttons of the conditions.
     *
     * @return array{rooms: string, price: string, floor: string, area: string} by the same keys as in SearchSummary
     */
    private function texts(Description $current): array
    {
        return [
            'rooms' => $this->range('rooms', $current->roomsMin, $current->roomsMax),
            'price' => $current->priceMax === null
                ? __('conditions.price.any')
                : __('conditions.price.max', ['price' => $this->money($current->priceMax, $current->currency)]),
            'floor' => __('conditions.floor.label', ['floor' => $this->floorText($current)]),
            'area' => $this->range('area', $current->areaMin, $current->areaMax),
        ];
    }

    /**
     * "до 9, не перший, не останній"
     */
    private function floorText(Description $current): string
    {
        // "Not the first" is from the second one, and people say the former
        $isNotFirst = $current->floorMin === 2 && $current->floorMax !== 2;
        $min = $isNotFirst ? null : $current->floorMin;

        return collect([
            $min !== null || $current->floorMax !== null ? $this->range('floor', $min, $current->floorMax) : null,
            $isNotFirst ? __('conditions.floor.not_first') : null,
            $current->notLastFloor ? __('conditions.floor.not_last') : null,
        ])->filter()->implode(', ') ?: __('conditions.floor.any');
    }

    /**
     * @param  string  $condition  a key in lang/uk/conditions.php with a text for every case
     */
    private function range(string $condition, ?int $min, ?int $max): string
    {
        return __("conditions.{$condition}.".match (true) {
            $min === null && $max === null => 'any',
            $min === null => 'max',
            $max === null => 'min',
            $min === $max => 'exact',
            default => 'between',
        }, ['min' => $min, 'max' => $max]);
    }

    private function money(int $amount, Currency $currency): string
    {
        return "{$this->number($amount)} {$currency->sign()}";
    }

    private function number(int $value): string
    {
        return number_format($value, thousands_separator: ' ');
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
}
