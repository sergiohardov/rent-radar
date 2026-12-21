<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('feeds', function (Blueprint $table) {
            $table->boolean('enabled')->default(true)->after('params');
            $table->unsignedSmallInteger('interval_minutes')->default(5)->after('enabled');
            // Ids of the listings at the top when the list was last read in full: the next poll reads down to them
            $table->json('read_until_ids')->nullable()->after('interval_minutes');
            // Empty means the feed is due now
            $table->timestamp('next_poll_at')->nullable()->after('read_until_ids');
            $table->timestamp('last_success_at')->nullable()->after('next_poll_at');
            $table->string('last_error', 1000)->nullable()->after('last_success_at');
            // Failures in a row, zero once a poll works again
            $table->unsignedSmallInteger('failures')->default(0)->after('last_error');
        });
    }

    public function down(): void
    {
        Schema::table('feeds', function (Blueprint $table) {
            $table->dropColumn(['enabled', 'interval_minutes', 'read_until_ids', 'next_poll_at', 'last_success_at', 'last_error', 'failures']);
        });
    }
};
