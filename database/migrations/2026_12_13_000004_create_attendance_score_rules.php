<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_score_rules', function (Blueprint $table) {
            $table->date('effective_month')->primary();
            foreach (['start', 'absent', 'excused', 'late'] as $field) {
                $table->decimal($field, 5, 2);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_score_rules');
    }
};
