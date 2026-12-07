<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['class_groups', 'homeroom_assignment_history'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('second_homeroom_teacher_id')->nullable()->constrained('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['homeroom_assignment_history', 'class_groups'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('second_homeroom_teacher_id'));
        }
    }
};
