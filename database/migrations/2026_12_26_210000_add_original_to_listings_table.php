<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            // "olx:944852868": the same for a listing and its copies on other sites
            $table->string('original_key')->nullable()->index()->after('external_id');
            $table->boolean('is_owner')->nullable()->after('area');
        });

        // All the saved ones are from DIM.RIA so far, none is a copy
        DB::table('listings')->update(['original_key' => DB::raw("concat(source, ':', external_id)")]);
    }

    public function down(): void
    {
        Schema::table('listings', fn (Blueprint $table) => $table->dropColumn(['original_key', 'is_owner']));
    }
};
