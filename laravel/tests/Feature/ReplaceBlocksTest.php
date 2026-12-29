<?php

use App\Enums\PlaceKind;
use App\Models\Search;
use App\Models\SearchDraft;
use App\Services\Descriptions\MentionedPlace;
use App\Services\Places\Shape;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\FakeDescriptionReader;

function replaceBlocks(): void
{
    (require database_path('migrations/2026_12_30_090000_replace_blocks_between_streets.php'))->up();
}

it('keeps the place of a search that was a block between streets', function () {
    $outline = new Shape([[[46.47, 30.74], [46.48, 30.74], [46.48, 30.75], [46.47, 30.74]]]);
    $place = Search::factory()->create()->places()->create(['kind' => PlaceKind::Point, 'mention' => 'між вулицями', 'wanted' => true, 'shape' => $outline]);
    DB::table('search_places')->update(['kind' => 'block', 'radius' => null]);

    replaceBlocks();

    expect($place->refresh())->kind->toBe(PlaceKind::Point)->radius->toBe(500)->shape->toEqual($outline);
});

it('drops only the drafts with a block', function () {
    $draft = fn (string $kind) => tap(SearchDraft::factory()->create(['description' => FakeDescriptionReader::description(
        places: [new MentionedPlace('Канатна', null, true, PlaceKind::Street)],
    )]), fn (SearchDraft $draft) => DB::table('search_drafts')->where('id', $draft->id)
        ->update(['description' => DB::raw("json_set(description, '$.places[0].kind', '{$kind}', '$.places[0].streets', json_array('Канатна'))")]));
    [$street, $block] = [$draft('street'), $draft('block')];

    replaceBlocks();

    // and a draft of the previous release is read, though its places have one more key
    expect(SearchDraft::find($block->id))->toBeNull()
        ->and(SearchDraft::find($street->id)->description->places[0]->mention)->toBe('Канатна');
});
