<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * On a second connection, an in-memory SQLite database whatever the main one is.
 */
return new class extends Migration
{
    protected $connection = 'second';

    public function up(): void
    {
        Schema::connection('second')->create('notes', function (Blueprint $table) {
            $table->id();
            $table->guestId('visitor_id');
            $table->foreignId('account_id')->nullable();
            $table->string('body');
        });
    }

    public function down(): void
    {
        Schema::connection('second')->dropIfExists('notes');
    }
};
