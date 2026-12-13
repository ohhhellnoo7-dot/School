<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('english_activity_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->string('activity', 32);
            $table->decimal('marks', 4, 2);
            $table->timestamps();
            $table->unique(['school_class_id', 'month', 'student_id', 'activity'], 'english_activity_month_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('english_activity_scores');
    }
};
