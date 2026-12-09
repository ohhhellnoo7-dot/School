<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('timetable_class_resets', function (Blueprint $table) {
            $table->uuid('batch')->primary();
            $table->unsignedBigInteger('timetable_owner_id');
            $table->string('academic_year', 9);
            $table->json('snapshot');
            $table->unique(['timetable_owner_id', 'academic_year']);
        });

        $settings = DB::table('timetable_reset_settings')->where('id', 1);
        $state = $settings->first();
        $snapshot = json_decode($state->teaching_assignments ?? '{}', true);
        if ($state->batch && isset($snapshot['class_scope'])) {
            $scope = $snapshot['class_scope'];
            $selected = DB::table('school_classes')->find($scope['selected_class'] ?? $scope['class_ids'][0]);
            DB::table('timetable_class_resets')->insert([
                'batch' => $state->batch,
                'timetable_owner_id' => ($selected->shared_timetable_class_id ?? null) ?: ($selected->id ?? $scope['class_ids'][0]),
                'academic_year' => $scope['academic_year'],
                'snapshot' => $state->teaching_assignments,
            ]);
            $settings->update(['batch' => null, 'restore_until' => null, 'teaching_assignments' => null]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('timetable_class_resets');
    }
};
