<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assignment_students', fn (Blueprint $table) => $table->decimal('team_score', 4, 2)->nullable());

        // Only inherit an existing mark when the team's graded files agree.
        $teams = DB::table('assignment_students as m')
            ->join('assignment_submissions as s', fn ($join) => $join
                ->on('s.assignment_id', 'm.assignment_id')->on('s.student_id', 'm.student_id'))
            ->whereNotNull('m.team')->whereNotNull('s.score')
            ->groupBy('m.assignment_id', 'm.team')->havingRaw('MIN(s.score) = MAX(s.score)')
            ->selectRaw('m.assignment_id, m.team, MAX(s.score) as score')->get();
        foreach ($teams as $team) {
            DB::table('assignment_students')->where('assignment_id', $team->assignment_id)
                ->where('team', $team->team)->update(['team_score' => $team->score]);
        }
    }

    public function down(): void
    {
        Schema::table('assignment_students', fn (Blueprint $table) => $table->dropColumn('team_score'));
    }
};
