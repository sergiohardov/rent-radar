<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Whose message the model has read. Empty when it was asked about a listing
        Schema::table('model_calls', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('id')->constrained()->nullOnDelete();
        });

        // The same as daily_limit_cents, but for what people write. Apart, so that they cannot
        // leave the cards of everybody without answers
        Schema::table('settings', function (Blueprint $table) {
            $table->unsignedInteger('description_limit_cents')->default(20)->after('daily_limit_cents');
        });
    }

    public function down(): void
    {
        Schema::table('settings', fn (Blueprint $table) => $table->dropColumn('description_limit_cents'));
        Schema::table('model_calls', fn (Blueprint $table) => $table->dropConstrainedForeignId('user_id'));
    }
};
