<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->guestId();
            $table->foreignId('user_id')->nullable()->index();
        });

        Schema::create('cart_lines', function (Blueprint $table) {
            $table->id();
            // Deleting a merged cart would take its lines with it.
            $table->foreignId('cart_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_lines');
        Schema::dropIfExists('carts');
    }
};
