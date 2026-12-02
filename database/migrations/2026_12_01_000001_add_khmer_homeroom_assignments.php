<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_groups', function (Blueprint $table) {
            $table->foreignId('homeroom_teacher_id')->nullable()->constrained('users')->nullOnDelete();
            $table->index('homeroom_teacher_id');
            $table->date('homeroom_starts_on')->nullable();
        });
        Schema::table('employee_salary_payments', function (Blueprint $table) {
            $table->unsignedInteger('homeroom_cents')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('employee_salary_payments', fn (Blueprint $table) => $table->dropColumn('homeroom_cents'));
        Schema::table('class_groups', function (Blueprint $table) {
            $table->dropIndex(['homeroom_teacher_id']);
            $table->dropConstrainedForeignId('homeroom_teacher_id');
            $table->dropColumn('homeroom_starts_on');
        });
    }
};
