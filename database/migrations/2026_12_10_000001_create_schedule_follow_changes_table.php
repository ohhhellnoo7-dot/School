<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_follow_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->string('academic_year', 9);
            $table->json('snapshot');
            $table->index(['school_class_id', 'academic_year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_follow_changes');
    }
};
