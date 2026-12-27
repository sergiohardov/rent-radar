<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "The bot is wrong" under a card, one for a card
        Schema::create('feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The search may be deleted and its decisions with it, the mistake is still to be looked at
            $table->foreignId('decision_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('listing_id')->nullable()->constrained()->nullOnDelete();
            // App\Feedback\FeedbackReason
            $table->string('reason');
            // Which wish, when it is about one
            $table->foreignId('criterion_id')->nullable()->constrained('criteria')->nullOnDelete();
            $table->text('comment')->nullable();
            // What the bot decided by: the listing and the search may change since then
            $table->json('snapshot');
            // App\Feedback\FeedbackStatus
            $table->string('status');
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feedback');
    }
};
