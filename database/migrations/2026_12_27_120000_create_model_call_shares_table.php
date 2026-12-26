<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Whose call to a model it was. One call about a listing may be for several people
        Schema::create('model_call_shares', function (Blueprint $table) {
            $table->foreignId('model_call_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // In millionths of a dollar. All the shares of a call make its cost
            $table->unsignedInteger('cost');

            $table->primary(['model_call_id', 'user_id']);
        });

        // Whose the calls about listings were is not known any more, those about descriptions are of one person
        DB::table('model_call_shares')->insertUsing(
            ['model_call_id', 'user_id', 'cost'],
            DB::table('model_calls')->select('id', 'user_id', 'cost')->whereNotNull('user_id'),
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('model_call_shares');
    }
};
