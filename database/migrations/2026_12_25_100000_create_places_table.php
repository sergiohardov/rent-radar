<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cities', function (Blueprint $table) {
            // The number of the boundary in OpenStreetMap: names repeat, numbers do not
            $table->unsignedBigInteger('osm_id')->nullable()->after('region');
        });

        Schema::create('places', function (Blueprint $table) {
            $table->id();
            $table->foreignId('city_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // Lines of points: a street comes in pieces
            $table->json('shape');
            $table->timestamps();

            // Not unique: a city may have two streets with one name, far from each other
            $table->index(['city_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('places');
        Schema::table('cities', fn (Blueprint $table) => $table->dropColumn('osm_id'));
    }
};
