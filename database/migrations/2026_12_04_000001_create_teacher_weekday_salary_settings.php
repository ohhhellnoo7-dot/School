<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teacher_weekday_salary_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_id')->constrained('users')->cascadeOnDelete();
            $table->date('effective_month');
            $table->string('type');
            $table->unsignedInteger('monthly_cents')->nullable();
            $table->unsignedInteger('daily_cents')->nullable();
            $table->unsignedInteger('hourly_cents')->nullable();
            $table->unsignedSmallInteger('daily_minutes');
            $table->unsignedTinyInteger('day_sessions');
            $table->unsignedTinyInteger('evening_sessions');
            $table->string('single_day_session');
            $table->date('service_started_on');
            $table->json('days');
            $table->boolean('paid_leave');
            $table->boolean('paid_holidays');
            $table->unique(['teacher_id', 'effective_month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_weekday_salary_settings');
    }
};
