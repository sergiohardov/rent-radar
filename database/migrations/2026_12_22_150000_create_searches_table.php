<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What a person is looking for. An empty condition means no limit
        Schema::create('searches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('city_id')->constrained();
            // In hryvnias. All limits are inclusive: "up to the 10th floor" lets the 10th through
            $table->unsignedInteger('price_max')->nullable();
            $table->unsignedTinyInteger('rooms_min')->nullable();
            $table->unsignedTinyInteger('rooms_max')->nullable();
            $table->tinyInteger('floor_min')->nullable();
            $table->tinyInteger('floor_max')->nullable();
            $table->boolean('not_last_floor')->default(false);
            // Square metres
            $table->unsignedSmallInteger('area_min')->nullable();
            $table->unsignedSmallInteger('area_max')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('searches');
    }
};
