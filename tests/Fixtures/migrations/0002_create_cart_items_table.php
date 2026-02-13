<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("CREATE COLLATION IF NOT EXISTS case_insensitive (provider = icu, locale = 'und-u-ks-level2', deterministic = false)");
        }

        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->guestId();
            $table->foreignId('user_id')->nullable()->index();
            $table->unsignedInteger('product_id')->nullable();
            // Case-insensitive on every database, as MySQL's default collation is.
            $table->string('sku')->nullable()->collation(match (DB::getDriverName()) {
                'sqlite' => 'nocase',
                'pgsql' => 'case_insensitive',
                default => null,
            });
            $table->unsignedInteger('quantity')->default(1);
            $table->timestamps();
            $table->unique(['user_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_items');
    }
};
