<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        // SQLite table rebuilds can drop the expression columns from this index.
        DB::statement('DROP INDEX IF EXISTS class_groups_program_grade_section_unique');
        DB::statement("CREATE UNIQUE INDEX class_groups_program_grade_section_unique ON class_groups (program, grade, UPPER(COALESCE(section, '')), COALESCE(class_days, 'weekday'))");
    }

    public function down(): void
    {
        // This restores the index defined by the class study days migration.
    }
};
