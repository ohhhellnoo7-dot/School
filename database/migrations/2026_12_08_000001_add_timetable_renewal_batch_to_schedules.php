<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedules', fn (Blueprint $table) => $table->uuid('renewal_batch')->nullable()->index());
    }

    public function down(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->dropIndex(['renewal_batch']);
            $table->dropColumn('renewal_batch');
        });
    }
};
