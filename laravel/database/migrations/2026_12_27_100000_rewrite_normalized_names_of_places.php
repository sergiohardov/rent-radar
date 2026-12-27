<?php

use App\Services\Places\PlaceName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Канатна" and "Канатная" have become one name, see PlaceName. The saved ones are written anew, and
 * of two that are the same now the first stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        $known = $changed = $same = [];
        foreach (DB::table('place_names')->orderBy('id')->get() as $row) {
            $normalized = PlaceName::of($row->name)->normalized();

            if (isset($known["{$row->place_id} {$normalized}"])) {
                $same[] = $row->id;
            } elseif ($normalized !== $row->normalized) {
                $changed[$row->id] = $normalized;
            }
            $known["{$row->place_id} {$normalized}"] = true;
        }

        // First these: a name is unique in its place
        foreach (array_chunk($same, 500) as $ids) {
            DB::table('place_names')->whereIn('id', $ids)->delete();
        }
        foreach ($changed as $id => $normalized) {
            DB::table('place_names')->where('id', $id)->update(['normalized' => $normalized]);
        }
    }

    /**
     * The code before it finds the old names too, only without the Russian endings.
     */
    public function down(): void {}
};
