<?php

use App\Services\Sources\DimRia\DimRiaListingMapper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // As the site writes it: it is looked for in the directory of places, like the district
        Schema::table('listings', fn (Blueprint $table) => $table->string('complex')->nullable()->after('district'));

        // The saved listings have it in the site's answer. All of them are from DIM.RIA so far
        $mapper = new DimRiaListingMapper;
        foreach (DB::table('listings')->select('id', 'raw')->lazyById(100) as $listing) {
            $complex = $mapper->map(json_decode($listing->raw, true))->complex;

            DB::table('listings')->where('id', $listing->id)->update(['complex' => $complex]);
        }
    }

    public function down(): void
    {
        Schema::table('listings', fn (Blueprint $table) => $table->dropColumn('complex'));
    }
};
