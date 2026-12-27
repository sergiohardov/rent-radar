<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row: what an admin changes in the panel, without access to the server
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            // Encrypted with APP_KEY. Empty: the key from .env is used
            $table->text('openai_key')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
    }
};
