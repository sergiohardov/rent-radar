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
        // As the site writes it, without the house: it is looked for in the directory of places
        Schema::table('listings', fn (Blueprint $table) => $table->string('street')->nullable()->after('address'));

        // The saved listings have it in the site's answer. All of them are from DIM.RIA so far
        $mapper = new DimRiaListingMapper;
        foreach (DB::table('listings')->select('id', 'raw')->lazyById(100) as $listing) {
            $street = $mapper->map(json_decode($listing->raw, true))->street;

            DB::table('listings')->where('id', $listing->id)->update(['street' => $street]);
        }
    }

    public function down(): void
    {
        Schema::table('listings', fn (Blueprint $table) => $table->dropColumn('street'));
    }
};
