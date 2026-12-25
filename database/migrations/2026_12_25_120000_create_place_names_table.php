<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('place_names', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // The same in a simple form, see PlaceName: people and sites write one name differently
            $table->string('normalized')->index();
            $table->timestamps();

            $table->unique(['place_id', 'normalized']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('place_names');
    }
};
