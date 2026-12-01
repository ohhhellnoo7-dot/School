<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teacher_excuses', function (Blueprint $table) {
            $table->uuid('submission_key')->nullable();
            $table->unique(['teacher_id', 'submission_key']);
        });
    }

    public function down(): void
    {
        Schema::table('teacher_excuses', function (Blueprint $table) {
            $table->dropUnique(['teacher_id', 'submission_key']);
            $table->dropColumn('submission_key');
        });
    }
};
