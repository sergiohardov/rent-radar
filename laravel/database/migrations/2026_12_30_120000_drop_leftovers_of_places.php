<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The model does not read places in the text any more, and people do not ask to add them. The code
 * has not used these since v0.16.0, so the previous release works without them too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('place_request_user');
        Schema::dropIfExists('place_requests');
        Schema::table('listings', fn (Blueprint $table) => $table->dropColumn('text_places'));
    }

    /**
     * Empty ones, as they were made.
     */
    public function down(): void
    {
        Schema::table('listings', fn (Blueprint $table) => $table->json('text_places')->nullable()->after('complex'));
        Schema::create('place_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('city_id')->constrained()->cascadeOnDelete();
            $table->string('kind');
            $table->string('mention');
            $table->string('normalized');
            $table->foreignId('place_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['city_id', 'kind', 'normalized']);
        });
        Schema::create('place_request_user', function (Blueprint $table) {
            $table->foreignId('place_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['place_request_id', 'user_id']);
        });
    }
};
