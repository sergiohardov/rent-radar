<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the person wrote. A change is read together with it: "no, better optional" means nothing alone
        Schema::table('searches', function (Blueprint $table) {
            $table->text('text')->nullable()->after('status');
        });

        // The search the draft will change. Empty when it will become a new one
        Schema::table('search_drafts', function (Blueprint $table) {
            $table->foreignId('search_id')->nullable()->after('user_id')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('search_drafts', fn (Blueprint $table) => $table->dropConstrainedForeignId('search_id'));
        Schema::table('searches', fn (Blueprint $table) => $table->dropColumn('text'));
    }
};
