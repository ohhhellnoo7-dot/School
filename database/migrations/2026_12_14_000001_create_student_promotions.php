<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_promotions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('program');
            $table->string('academic_year');
            $table->string('decision');
            $table->json('source_classes');
            $table->json('destination_classes');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at');
            $table->unique(['academic_year', 'program', 'student_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_promotions');
    }
};
