<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            // How much the language model may cost a day, in cents of a dollar. Zero: do not ask it
            $table->unsignedInteger('daily_limit_cents')->default(50)->after('openai_key');
        });
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn('daily_limit_cents');
        });
    }
};
