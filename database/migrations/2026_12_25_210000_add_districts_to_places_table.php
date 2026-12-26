<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('places', function (Blueprint $table) {
            // App\Places\PlaceKind. All that is saved so far are streets
            $table->string('kind')->default('street')->after('city_id');
            // One of the few large districts a city is officially divided into, with the usual ones inside
            $table->boolean('is_borough')->default(false)->after('name');
            // The map has no boundary for most districts
            $table->json('shape')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('places')->where('kind', '!=', 'street')->delete();
        Schema::table('places', function (Blueprint $table) {
            $table->dropColumn(['kind', 'is_borough']);
            $table->json('shape')->nullable(false)->change();
        });
    }
};
