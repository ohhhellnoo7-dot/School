<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assignments', fn (Blueprint $table) => $table->uuid('publication_id')->nullable()->index());
    }

    public function down(): void
    {
        Schema::table('assignments', function (Blueprint $table) {
            $table->dropIndex(['publication_id']);
            $table->dropColumn('publication_id');
        });
    }
};
