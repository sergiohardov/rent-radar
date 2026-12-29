<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * There are no blocks between streets any more. A search must not lose its place: without one it
     * would take the whole city. So it looks around the same outline, as around a point of the map.
     */
    public function up(): void
    {
        DB::table('search_places')->where('kind', 'block')->update(['kind' => 'point', 'radius' => 500]);

        // A draft is not a search yet, and the one it changes stays as it is
        DB::table('search_drafts')
            ->whereRaw("json_search(description, 'one', 'block', null, '$.places[*].kind') is not null")
            ->delete();
    }

    /**
     * Which of the points were blocks is not known, and the previous release reads them as they are.
     */
    public function down(): void {}
};
