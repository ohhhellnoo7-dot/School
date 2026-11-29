<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_salary_payments', fn (Blueprint $table) => $table->unsignedInteger('weekend_cents')->nullable());
    }

    public function down(): void
    {
        Schema::table('employee_salary_payments', fn (Blueprint $table) => $table->dropColumn('weekend_cents'));
    }
};
