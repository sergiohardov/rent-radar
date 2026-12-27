<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Hidden, not deleted: an import would bring it back, and it may be in someone's search
        Schema::table('places', fn (Blueprint $table) => $table->timestamp('hidden_at')->nullable()->after('shape'));
    }

    public function down(): void
    {
        Schema::table('places', fn (Blueprint $table) => $table->dropColumn('hidden_at'));
    }
};
