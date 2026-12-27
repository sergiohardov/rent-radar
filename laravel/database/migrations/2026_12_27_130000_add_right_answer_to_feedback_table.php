<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the model had to answer about the wish, an admin says it
        Schema::table('feedback', fn (Blueprint $table) => $table->string('right_answer')->nullable()->after('criterion_id'));
    }

    public function down(): void
    {
        Schema::table('feedback', fn (Blueprint $table) => $table->dropColumn('right_answer'));
    }
};
