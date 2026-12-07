<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_groups', function (Blueprint $table) {
            $table->unsignedTinyInteger('homeroom_sessions')->default(2);
        });

        Schema::create('homeroom_assignment_history', function (Blueprint $table) {
            $table->foreignId('class_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('teacher_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('effective_month');
            $table->unsignedTinyInteger('sessions');
            $table->primary(['class_group_id', 'effective_month']);
            $table->index(['teacher_id', 'effective_month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('homeroom_assignment_history');
        Schema::table('class_groups', fn (Blueprint $table) => $table->dropColumn('homeroom_sessions'));
    }
};
