<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where a person looks for a flat
        Schema::create('search_places', function (Blueprint $table) {
            $table->id();
            $table->foreignId('search_id')->constrained()->cascadeOnDelete();
            // Empty when the bot does not know such a place
            $table->foreignId('place_id')->nullable()->constrained()->nullOnDelete();
            // App\Places\PlaceKind
            $table->string('kind');
            // In the words of the person, and the larger place named with it
            $table->string('mention');
            $table->string('within')->nullable();
            // False: the person does not want to live there
            $table->boolean('wanted');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_places');
    }
};
