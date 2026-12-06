<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['teacher_excuses', 'teacher_attendances'] as $table) {
            Schema::table($table, fn (Blueprint $table) => $table->boolean('paid_excuse')->default(false));
        }
    }

    public function down(): void
    {
        foreach (['teacher_excuses', 'teacher_attendances'] as $table) {
            Schema::table($table, fn (Blueprint $table) => $table->dropColumn('paid_excuse'));
        }
    }
};
