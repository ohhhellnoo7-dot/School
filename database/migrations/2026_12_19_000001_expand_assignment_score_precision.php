<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $this->resize(7);
    }

    public function down(): void
    {
        $this->resize(4);
    }

    private function resize(int $precision): void
    {
        Schema::table('assignment_submissions', fn (Blueprint $table) => $table->decimal('score', $precision, 2)->nullable()->change());
        Schema::table('assignment_students', fn (Blueprint $table) => $table->decimal('team_score', $precision, 2)->nullable()->change());
    }
};
