<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every call to a language model and what it cost
        Schema::create('model_calls', function (Blueprint $table) {
            $table->id();
            // The money is spent even if the listing is gone later
            $table->foreignId('listing_id')->nullable()->constrained()->nullOnDelete();
            $table->string('model');
            $table->unsignedInteger('input_tokens');
            $table->unsignedInteger('output_tokens');
            // Millionths of a dollar: a call costs far less than a cent, and whole numbers add up exactly
            $table->unsignedInteger('cost');
            $table->unsignedInteger('duration_ms');
            // No usable answer. It may still be paid
            $table->boolean('failed');
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('model_calls');
    }
};
