<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_salary_payments', fn (Blueprint $table) => $table->unsignedInteger('verified_evening_cents')->default(0));
    }

    public function down(): void
    {
        Schema::table('employee_salary_payments', fn (Blueprint $table) => $table->dropColumn('verified_evening_cents'));
    }
};
