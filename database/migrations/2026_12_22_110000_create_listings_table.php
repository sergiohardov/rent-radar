<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per listing, shared by everyone who searches. Empty means the site does not say
        Schema::create('listings', function (Blueprint $table) {
            $table->id();
            // The site, one of App\Sources\SourceName, and the listing's id there
            $table->string('source', 20);
            $table->string('external_id', 64);
            $table->foreignId('city_id')->constrained();
            $table->string('url', 500);
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->string('address')->nullable();
            // As on the site: a whole amount and its currency code
            $table->unsignedInteger('price')->nullable();
            $table->char('currency', 3)->nullable();
            $table->unsignedTinyInteger('rooms')->nullable();
            // Signed: a basement floor is below zero
            $table->tinyInteger('floor')->nullable();
            $table->unsignedTinyInteger('floors_total')->nullable();
            $table->decimal('area', 7, 2)->nullable();
            // The main photo first
            $table->json('photo_urls');
            // The site's whole answer, to map it again if the adapter was wrong
            $table->json('raw');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['source', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('listings');
    }
};
