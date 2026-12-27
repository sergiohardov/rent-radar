<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feeds', function (Blueprint $table) {
            $table->id();
            // The site, one of App\Sources\SourceName
            $table->string('source', 20);
            $table->foreignId('city_id')->constrained();
            // How the site names the city, e.g. DIM.RIA's state_id and city_id
            $table->json('params');
            $table->timestamps();

            $table->unique(['source', 'city_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feeds');
    }
};
