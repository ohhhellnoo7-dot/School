<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->timestamp('binned_at')->nullable()->index();
        });

        DB::table('schedules')->whereNotNull('cancelled_at')->where('vacated_by_subject_stop', false)
            ->whereExists(function ($query) {
                $query->selectRaw('1')->from('subjects')
                    ->whereColumn('subjects.id', 'schedules.subject_id')
                    ->whereColumn('subjects.updated_at', 'schedules.updated_at');
            })->update(['binned_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->dropIndex(['binned_at']);
            $table->dropColumn('binned_at');
        });
    }
};
