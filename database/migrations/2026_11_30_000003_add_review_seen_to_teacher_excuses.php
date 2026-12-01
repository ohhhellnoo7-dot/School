<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teacher_excuses', fn (Blueprint $table) => $table->timestamp('review_seen_at')->nullable());
        DB::table('teacher_excuses')->whereNotNull('reviewed_at')->update(['review_seen_at' => DB::raw('reviewed_at')]);
    }

    public function down(): void
    {
        Schema::table('teacher_excuses', fn (Blueprint $table) => $table->dropColumn('review_seen_at'));
    }
};
