<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('timetable_reset_settings', fn (Blueprint $table) => $table->json('teaching_assignments')->nullable());
    }

    public function down(): void
    {
        Schema::table('timetable_reset_settings', fn (Blueprint $table) => $table->dropColumn('teaching_assignments'));
    }
};
