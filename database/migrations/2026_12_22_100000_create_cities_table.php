<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cities', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            // Ukraine has several towns with the same name, the region tells them apart
            $table->string('region');
            $table->timestamps();

            $table->unique(['name', 'region']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cities');
    }
};
