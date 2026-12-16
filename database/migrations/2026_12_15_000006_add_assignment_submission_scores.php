<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assignment_submissions', function (Blueprint $table) {
            $table->decimal('score', 4, 2)->nullable();
            $table->uuid('revision')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('assignment_submissions', fn (Blueprint $table) => $table->dropColumn(['score', 'revision']));
    }
};
