<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('search_criteria', function (Blueprint $table) {
            // The opposite answer to a required wish rejects the flat, to another one is only shown
            $table->boolean('required')->default(false)->after('expected');
        });

        Schema::table('decisions', function (Blueprint $table) {
            // App\Matching\DecisionStatus. The listings that suited before there were wishes stay approved
            $table->string('status')->default('approved')->after('listing_id');
            // Which wishes the listing breaks, with its own words. Only for a rejected one
            $table->text('reason')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('decisions', function (Blueprint $table) {
            $table->dropColumn(['status', 'reason']);
        });

        Schema::table('search_criteria', function (Blueprint $table) {
            $table->dropColumn('required');
        });
    }
};
