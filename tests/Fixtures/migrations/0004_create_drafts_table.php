<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drafts', function (Blueprint $table) {
            $table->id();
            $table->guestId();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('title');
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drafts');
    }
};
