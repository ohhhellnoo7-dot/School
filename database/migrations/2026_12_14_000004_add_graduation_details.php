<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_promotions', function (Blueprint $table) {
            $table->json('graduation_details')->nullable();
            $table->index(['decision', 'decided_at']);
        });
    }

    public function down(): void
    {
        Schema::table('student_promotions', function (Blueprint $table) {
            $table->dropIndex(['decision', 'decided_at']);
            $table->dropColumn('graduation_details');
        });
    }
};
