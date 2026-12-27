<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Listings that suit a search. The rejected ones are the vast majority and are not
        // kept: the reason can be counted again from the listing and the search
        Schema::create('decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('search_id')->constrained()->cascadeOnDelete();
            $table->foreignId('listing_id')->constrained()->cascadeOnDelete();
            // What the search asks and the listing does not say, a list of App\Matching\Condition
            $table->json('unknown');
            $table->timestamps();

            $table->unique(['search_id', 'listing_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('decisions');
    }
};
