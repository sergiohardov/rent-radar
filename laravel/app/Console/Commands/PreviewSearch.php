<?php

namespace App\Console\Commands;

use App\Enums\Condition;
use App\Enums\EuroTwoRoomChoice;
use App\Models\Listing;
use App\Models\Search;
use App\Models\SearchPlace;
use App\Services\Matching\FieldFilter;
use App\Services\Matching\FilterResult;
use App\Services\Matching\WishFilter;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Compares a search with the listings already saved and only prints: nothing is stored or sent.
 * The wishes are checked by the answers already saved, the model is not asked.
 */
class PreviewSearch extends Command
{
    protected $signature = 'searches:preview
        {search : the id of the search}
        {--limit=100 : how many of the newest listings to check}';

    protected $description = 'Show which saved listings suit a search and why the rest do not';

    public function handle(FieldFilter $filter, WishFilter $wishes): int
    {
        $search = Search::with('city', 'wishes', 'places.place.city', 'places.place.names')->find($this->argument('search'));
        if ($search === null) {
            $this->error("No search with id {$this->argument('search')}");

            return self::FAILURE;
        }

        $this->info("{$search->city->name}: {$this->conditions($search)}");

        $listings = Listing::with('answers')->where('city_id', $search->city_id)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
            ->latest('id')
            ->limit((int) $this->option('limit'))
            // without the site's whole answer, which is large and not needed here
            ->get(['id', 'url', 'price', 'currency', 'rooms', 'floor', 'floors_total', 'area', 'title', 'description', 'street', 'district', 'complex']);

        if ($listings->isEmpty()) {
            $this->warn('No saved listings in this city yet.');

            return self::SUCCESS;
        }

        $suitable = $rejected = [];
        $filter = $filter->forPass();
        foreach ($listings as $listing) {
            $result = $filter->check($search, $listing);

            // The model is asked only about what suits by the fields, so the wishes go second
            $reasons = $result->passes() ? $wishes->reasons($search, $listing) : array_column($result->failed, 'value');

            if ($reasons === []) {
                $suitable[] = $this->row($listing, $this->notes($search, $listing, $result));
            } else {
                $rejected[] = $this->row($listing, $reasons);
            }
        }

        $this->printRows('Suits', 'Notes', $suitable, $listings->count());
        $this->printRows('Rejected', 'Rejected by', $rejected, $listings->count());

        return self::SUCCESS;
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function printRows(string $title, string $notesHeader, array $rows, int $total): void
    {
        $this->newLine();
        $this->info("{$title}: ".count($rows)." of {$total}");

        if ($rows !== []) {
            $this->table(['Price', 'Rooms', 'Floor', 'Area', $notesHeader, 'Link'], $rows);
        }
    }

    /**
     * What the person has to know about a flat that suits.
     *
     * @return list<string>
     */
    private function notes(Search $search, Listing $listing, FilterResult $result): array
    {
        $unanswered = $search->wishes->whereNotIn('criterion_id', $listing->answers->pluck('criterion_id'));

        return [
            ...($result->euroTwoRoom ? ['euro two-room'] : []),
            ...array_map(fn (Condition $condition) => "{$condition->value} unknown", $result->unknown),
            ...($unanswered->isNotEmpty() ? ['wishes not checked'] : []),
        ];
    }

    /**
     * @param  list<string>  $notes
     * @return list<string>
     */
    private function row(Listing $listing, array $notes): array
    {
        $unknown = '?';

        return [
            $listing->price !== null
                ? $this->money($listing->price).' '.($listing->currency->value ?? $unknown)
                : $unknown,
            (string) ($listing->rooms ?? $unknown),
            ($listing->floor ?? $unknown).'/'.($listing->floors_total ?? $unknown),
            $listing->area !== null ? "{$listing->area} m²" : $unknown,
            implode(', ', $notes),
            $listing->url,
        ];
    }

    /**
     * "price up to 15 000 UAH, rooms 2, floor up to 10, required: Можна з котом"
     */
    private function conditions(Search $search): string
    {
        $required = $search->wishes->where('required', true)->pluck('wish');

        $conditions = array_filter([
            $search->price_max !== null ? "price up to {$this->money($search->price_max)} {$search->price_currency->value}" : null,
            $this->range('rooms', $search->rooms_min, $search->rooms_max),
            $search->euro_two_room === EuroTwoRoomChoice::Reject ? 'no euro two-room' : null,
            $this->range('floor', $search->floor_min, $search->floor_max),
            $search->not_last_floor ? 'not last floor' : null,
            $this->range('area', $search->area_min, $search->area_max),
            $this->places('in', $search->places->where('wanted', true)),
            $this->places('not in', $search->places->where('wanted', false)),
            $required->isNotEmpty() ? 'required: '.$required->implode(', ') : null,
        ]);

        return $conditions === [] ? 'no conditions' : implode(', ', $conditions);
    }

    /**
     * @param  Collection<int, SearchPlace>  $places
     */
    private function places(string $title, Collection $places): ?string
    {
        $names = $places->map(fn (SearchPlace $place) => $place->place->name ?? "{$place->mention} (not checked)");

        return $names->isEmpty() ? null : "{$title}: ".$names->implode(', ');
    }

    private function range(string $name, ?int $min, ?int $max): ?string
    {
        return match (true) {
            $min === null && $max === null => null,
            $min === null => "{$name} up to {$max}",
            $max === null => "{$name} from {$min}",
            $min === $max => "{$name} {$min}",
            default => "{$name} {$min}-{$max}",
        };
    }

    private function money(int $amount): string
    {
        return number_format($amount, thousands_separator: ' ');
    }
}
