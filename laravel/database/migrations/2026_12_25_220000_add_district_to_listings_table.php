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
        // As the site writes it: it is looked for in the directory of places, like the street
        Schema::table('listings', fn (Blueprint $table) => $table->string('district')->nullable()->after('street'));

        // The saved listings have it in the site's answer. All of them are from DIM.RIA so far
        $mapper = new DimRiaListingMapper;
        foreach (DB::table('listings')->select('id', 'raw')->lazyById(100) as $listing) {
            $district = $mapper->map(json_decode($listing->raw, true))->district;

            DB::table('listings')->where('id', $listing->id)->update(['district' => $district]);
        }
    }

    public function down(): void
    {
        Schema::table('listings', fn (Blueprint $table) => $table->dropColumn('district'));
    }
};
