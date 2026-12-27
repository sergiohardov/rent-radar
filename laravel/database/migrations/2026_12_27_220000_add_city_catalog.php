<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('feeds', function (Blueprint $table) {
            $table->timestamp('baseline_at')->nullable();
            $table->timestamp('paused_until')->nullable();
            $table->unsignedInteger('card_failures')->default(0);
        });
        Schema::table('listings', function (Blueprint $table) {
            // Null status belongs to the original feed reader.
            $table->string('status', 12)->nullable();
            foreach (['actualized_at', 'last_changed_at', 'inactive_at', 'last_checked_at', 'next_check_at', 'requested_at'] as $name) {
                $table->timestamp($name)->nullable();
            }
            $table->boolean('missing')->default(false);
            $table->unsignedInteger('check_failures')->default(0);
            $table->string('last_error')->nullable();
            $table->index(['source', 'city_id', 'next_check_at']);
            $table->index(['city_id', 'status', 'published_at']);
            $table->index(['status', 'inactive_at']);
            $table->index('created_at');
        });
        Schema::table('searches', function (Blueprint $table) {
            $table->timestamp('started_at')->nullable();
            $table->unsignedTinyInteger('remaining')->default(0);
        });
        Schema::table('decisions', function (Blueprint $table) {
            $table->index('sent_at');
        });
        DB::table('searches')->update(['started_at' => now()]);
        DB::table('feeds')->where('source', 'dimria')->where('interval_minutes', 5)->update(['interval_minutes' => 10]);
    }

    public function down(): void
    {
        Schema::table('decisions', fn (Blueprint $table) => $table->dropIndex(['sent_at']));
        Schema::table('searches', fn (Blueprint $table) => $table->dropColumn(['started_at', 'remaining']));
        Schema::table('listings', function (Blueprint $table) {
            $table->dropIndex(['source', 'city_id', 'next_check_at']);
            $table->dropIndex(['city_id', 'status', 'published_at']);
            $table->dropIndex(['status', 'inactive_at']);
            $table->dropIndex(['created_at']);
            $table->dropColumn(['status', 'actualized_at', 'last_changed_at', 'inactive_at', 'last_checked_at', 'next_check_at', 'requested_at', 'missing', 'check_failures', 'last_error']);
        });
        Schema::table('feeds', fn (Blueprint $table) => $table->dropColumn(['baseline_at', 'paused_until', 'card_failures']));
    }
};
