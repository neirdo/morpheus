<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->guestId();
            $table->foreignId('user_id')->nullable()->index();
            // Unique, so a merge must delete the guest's profile before the user's takes its phone.
            $table->string('phone')->nullable()->unique();
            $table->string('timezone')->nullable();
            $table->string('locale')->nullable();
            $table->unsignedInteger('points')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profiles');
    }
};
