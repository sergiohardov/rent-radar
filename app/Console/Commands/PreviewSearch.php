<?php

namespace App\Console\Commands;

use App\Matching\Condition;
use App\Matching\EuroTwoRoomChoice;
use App\Matching\FieldFilter;
use App\Matching\FilterResult;
use App\Models\Listing;
use App\Models\Search;
use Illuminate\Console\Command;

/**
 * Compares a search with the listings already saved and only prints: nothing is stored or sent.
 */
class PreviewSearch extends Command
{
    protected $signature = 'searches:preview
        {search : the id of the search}
        {--limit=100 : how many of the newest listings to check}';

    protected $description = 'Show which saved listings suit a search and why the rest do not';

    public function handle(FieldFilter $filter): int
    {
        $search = Search::with('city')->find($this->argument('search'));
        if ($search === null) {
            $this->error("No search with id {$this->argument('search')}");

            return self::FAILURE;
        }

        $this->info("{$search->city->name}: {$this->conditions($search)}");

        $listings = Listing::where('city_id', $search->city_id)
            ->latest('id')
            ->limit((int) $this->option('limit'))
            // without the site's whole answer, which is large and not needed here
            ->get(['id', 'url', 'price', 'currency', 'rooms', 'floor', 'floors_total', 'area', 'title', 'description']);

        if ($listings->isEmpty()) {
            $this->warn('No saved listings in this city yet.');

            return self::SUCCESS;
        }

        $suitable = $rejected = [];
        foreach ($listings as $listing) {
            $result = $filter->check($search, $listing);

            if ($result->passes()) {
                $suitable[] = $this->row($listing, $this->notes($result));
            } else {
                $rejected[] = $this->row($listing, array_column($result->failed, 'value'));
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
    private function notes(FilterResult $result): array
    {
        return [
            ...($result->euroTwoRoom ? ['euro two-room'] : []),
            ...array_map(fn (Condition $condition) => "{$condition->value} unknown", $result->unknown),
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
     * "price up to 15 000 UAH, rooms 2, floor up to 10"
     */
    private function conditions(Search $search): string
    {
        $conditions = array_filter([
            $search->price_max !== null ? "price up to {$this->money($search->price_max)} {$search->price_currency->value}" : null,
            $this->range('rooms', $search->rooms_min, $search->rooms_max),
            $search->euro_two_room === EuroTwoRoomChoice::Reject ? 'no euro two-room' : null,
            $this->range('floor', $search->floor_min, $search->floor_max),
            $search->not_last_floor ? 'not last floor' : null,
            $this->range('area', $search->area_min, $search->area_max),
        ]);

        return $conditions === [] ? 'no conditions' : implode(', ', $conditions);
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
