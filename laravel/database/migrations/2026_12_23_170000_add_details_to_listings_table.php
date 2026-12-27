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
        Schema::table('listings', function (Blueprint $table) {
            // What the site keeps apart from the text, in words: "Без тварин". A language model
            // reads it. The default lets the previous release work with the new table
            $table->json('details')->default('[]')->after('address');
        });

        // The saved listings have it in the site's answer. All of them are from DIM.RIA so far
        $mapper = new DimRiaListingMapper;
        foreach (DB::table('listings')->select('id', 'raw')->lazyById(100) as $listing) {
            $details = $mapper->map(json_decode($listing->raw, true))->details;

            DB::table('listings')->where('id', $listing->id)->update(['details' => json_encode($details, JSON_UNESCAPED_UNICODE)]);
        }
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropColumn('details');
        });
    }
};
