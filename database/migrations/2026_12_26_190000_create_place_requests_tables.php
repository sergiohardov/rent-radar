<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Places people have asked an admin to add. Several people may ask for one
        Schema::create('place_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('city_id')->constrained()->cascadeOnDelete();
            // App\Places\PlaceKind
            $table->string('kind');
            // In the words of the first one, and in a simple form, see PlaceName
            $table->string('mention');
            $table->string('normalized');
            // What an admin has answered: the place, or closed without one
            $table->foreignId('place_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['city_id', 'kind', 'normalized']);
        });

        Schema::create('place_request_user', function (Blueprint $table) {
            $table->foreignId('place_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->primary(['place_request_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('place_request_user');
        Schema::dropIfExists('place_requests');
    }
};
