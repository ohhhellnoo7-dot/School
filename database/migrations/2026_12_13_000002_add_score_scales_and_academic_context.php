<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('curriculum_profiles', function (Blueprint $table) {
            $table->json('score_maxima')->nullable();
        });
        Schema::table('examinations', function (Blueprint $table) {
            // A shared timetable can serve several distinct class rosters.
            $table->unsignedBigInteger('score_class_id')->nullable()->index();
            $table->json('score_scheme')->nullable();
        });
        Schema::table('grades', function (Blueprint $table) {
            $table->json('academic_context')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('grades', fn (Blueprint $table) => $table->dropColumn('academic_context'));
        Schema::table('examinations', function (Blueprint $table) {
            $table->dropIndex(['score_class_id']);
            $table->dropColumn(['score_class_id', 'score_scheme']);
        });
        Schema::table('curriculum_profiles', fn (Blueprint $table) => $table->dropColumn('score_maxima'));
    }
};
