<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ClassLink school identifiers can exceed the 32-bit integer range.
     */
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->bigInteger('school_number')->nullable()->change();
        });
    }

    /**
     * Fails if any school_number exceeds the 32-bit integer range.
     */
    public function down(): void
    {
        Schema::table('schools', function (Blueprint $table) {
            $table->integer('school_number')->nullable()->change();
        });
    }
};
