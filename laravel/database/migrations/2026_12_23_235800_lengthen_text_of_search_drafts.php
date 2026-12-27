<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every correction is added to the description, so together they are longer than one message
        Schema::table('search_drafts', function (Blueprint $table) {
            $table->text('text')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('search_drafts', function (Blueprint $table) {
            $table->string('text', 1000)->nullable()->change();
        });
    }
};
