<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('school_classes', function (Blueprint $table) {
            $table->string('homework_month_policy', 16)->default('deadline');
        });
        Schema::create('homework_finalizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_class_id')->constrained()->restrictOnDelete();
            $table->date('month');
            $table->json('report');
            $table->unsignedBigInteger('administrator_id');
            $table->string('reason', 500);
            $table->timestamp('created_at');
            $table->index(['school_class_id', 'month', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('homework_finalizations');
        Schema::table('school_classes', fn (Blueprint $table) => $table->dropColumn('homework_month_policy'));
    }
};
