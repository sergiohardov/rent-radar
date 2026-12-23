<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A question about a flat, one for everybody: its answer is paid for once
        Schema::create('criteria', function (Blueprint $table) {
            $table->id();
            $table->string('question')->unique();
            $table->timestamps();
        });

        // What a person wishes besides the price, the rooms and the floor
        Schema::create('search_criteria', function (Blueprint $table) {
            $table->id();
            $table->foreignId('search_id')->constrained()->cascadeOnDelete();
            $table->foreignId('criterion_id')->constrained('criteria')->cascadeOnDelete();
            // In the person's words, it is shown on the card
            $table->string('wish');
            // The answer the person wants: yes or no
            $table->string('expected');
            $table->timestamps();

            $table->unique(['search_id', 'criterion_id']);
        });

        Schema::create('listing_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('listing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('criterion_id')->constrained('criteria')->cascadeOnDelete();
            // App\Questions\Answer
            $table->string('answer');
            $table->text('quote')->nullable();
            $table->timestamps();

            $table->unique(['listing_id', 'criterion_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_answers');
        Schema::dropIfExists('search_criteria');
        Schema::dropIfExists('criteria');
    }
};
