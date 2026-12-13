<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->date('month');
            $table->decimal('marks', 5, 2);
            $table->timestamps();
            $table->unique(['school_class_id', 'student_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_scores');
    }
};
